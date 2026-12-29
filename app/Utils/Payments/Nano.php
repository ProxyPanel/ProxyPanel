<?php

namespace App\Utils\Payments;

use App\Models\Payment;
use App\Utils\CurrencyExchange;
use App\Utils\Library\PaymentHelper;
use App\Utils\Library\Templates\Gateway;
use Http;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Log;
use Response;
use Throwable;

/**
 * Nano (XNO) paid straight to the shop's own account, read back from a Nano node. No processor, no keys on the server.
 *
 * Nano transfers carry no memo, so each payment asks for its own exact amount: the price rounded up to whole millionths
 * of an XNO, plus a tag of 1..999999 x 10^18 raw that no other recent Nano payment uses. A payment is complete when a
 * confirmed send of exactly that amount to the shop account appears after the payment was created.
 */
class Nano implements Gateway
{
    public const RAW_PER_XNO_DIGITS = 30; // 1 XNO = 10^30 raw

    private const TAG_MAX = 999999;

    private const TAG_WINDOW_DAYS = 7; // a tag is not reused within this many days

    private const CLOCK_SKEW = 120; // seconds a node's clock may differ from ours

    private const HISTORY_COUNT = 200;

    public static function metadata(): array
    {
        return [
            'key' => 'nano',
            'method' => ['other'],
            'settings' => [
                'nano_address' => null,
                'nano_rpc_url' => ['type' => 'url'],
            ],
        ];
    }

    public function purchase(Request $request): JsonResponse
    {
        $address = self::shopAddress();
        // XNO per one unit of the shop currency; the fawazahmed0 currency-api feed carries XNO
        $base = (string) sysConfig('standard_currency');
        $rate = cache()->get("nano_rate_$base") ?? CurrencyExchange::getCurrencyRate('XNO', $base, 'jsdelivrFile');
        if ($rate > 0) {
            cache()->put("nano_rate_$base", $rate, now()->addMinutes(10));
        }
        if ($address === null || ! $rate || $rate <= 0) {
            Log::alert('【Nano】未配置有效的收款地址或无法获取 XNO 汇率');

            return Response::json(['status' => 'fail', 'message' => trans('user.payment.order_creation.failed')]);
        }

        $payment = PaymentHelper::createPayment(auth()->id(), $request->input('id'), $request->input('amount'));
        $tag = self::freeTag();
        if ($tag === null) {
            $payment->failed();
            Log::alert('【Nano】没有可用的金额标记');

            return Response::json(['status' => 'fail', 'message' => trans('user.payment.order_creation.failed')]);
        }

        $raw = self::quoteRaw((float) $payment->amount * $rate, $tag);
        $payment->update(['qr_code' => 1, 'url' => self::paymentUri($address, $raw)]);
        $url = route('nano.checkout', ['trade_no' => $payment->trade_no]);

        return Response::json(['status' => 'success', 'url' => $url, 'message' => trans('user.payment.order_creation.success')]);
    }

    public function redirectPage(string $trade_no): View
    {
        $payment = Payment::uid()->with(['order', 'order.goods'])->whereTradeNo($trade_no)->firstOrFail();
        $goods = $payment->order->goods;
        [$address, $raw] = self::parseUri((string) $payment->url) ?? abort(404);

        return view('user.components.payment.default', [
            'payment' => $payment,
            'name' => $goods->name ?? trans('user.recharge_credit'),
            'days' => $goods->days ?? 0,
            'pay_type' => $payment->order->pay_type_label ?: 0,
            'pay_type_icon' => $payment->order->pay_type_icon,
            'nano' => ['address' => $address, 'amount' => self::rawToXno($raw)],
        ]);
    }

    /** Nano has no callbacks: payments are read from the node by {@see self::check()}. */
    public function notify(Request $request): void
    {
        abort(404);
    }

    /**
     * Look for a confirmed send that pays this payment; mark it paid when found. Safe to call repeatedly.
     */
    public static function check(Payment $payment, ?callable $rpc = null): bool
    {
        if ($payment->status !== 0 || ! ($parsed = self::parseUri((string) $payment->url))) {
            return false;
        }

        [$address, $raw] = $parsed;
        $rpc ??= self::rpc(...);
        $notBefore = $payment->created_at->getTimestamp() - self::CLOCK_SKEW;

        try {
            $hash = self::findPayment($address, $raw, $notBefore, $rpc);
        } catch (Throwable $e) {
            Log::warning('【Nano】节点查询失败：'.$e->getMessage());

            return false;
        }

        if ($hash === null) {
            return false;
        }

        Log::info("【Nano】支付单 $payment->trade_no 已由区块 $hash 支付");

        return PaymentHelper::paymentReceived($payment->trade_no);
    }

    /**
     * The hash of a confirmed send of exactly $raw to $address made at or after $notBefore, or null.
     *
     * @param  callable(string, array): array  $rpc
     */
    public static function findPayment(string $address, string $raw, int $notBefore, callable $rpc): ?string
    {
        $candidates = [];

        $receivable = $rpc('receivable', ['account' => $address, 'threshold' => $raw, 'source' => 'true', 'count' => (string) self::HISTORY_COUNT]);
        foreach ((array) ($receivable['blocks'] ?? []) as $hash => $info) {
            if (is_array($info) && ($info['amount'] ?? null) === $raw) {
                $candidates[] = (string) $hash;
            }
        }

        $history = $rpc('account_history', ['account' => $address, 'count' => (string) self::HISTORY_COUNT, 'raw' => 'true']);
        foreach ((array) ($history['history'] ?? []) as $entry) {
            if (in_array($entry['subtype'] ?? $entry['type'] ?? null, ['receive', 'open'], true) && ($entry['amount'] ?? null) === $raw && ! empty($entry['link'])) {
                $candidates[] = (string) $entry['link']; // the send block this receive pocketed
            }
        }

        $candidates = array_values(array_unique(array_filter($candidates, static fn ($h) => preg_match('/^[0-9A-F]{64}$/i', $h))));
        if (! $candidates) {
            return null;
        }

        $info = $rpc('blocks_info', ['hashes' => $candidates, 'json_block' => 'true', 'include_not_found' => 'true']);
        foreach ($candidates as $hash) {
            $block = $info['blocks'][$hash] ?? $info['blocks'][strtoupper($hash)] ?? null;
            if (! is_array($block)) {
                continue;
            }
            $to = self::normalizeAddress((string) ($block['contents']['link_as_account'] ?? ''));
            if (($block['confirmed'] ?? null) === 'true'
                && ($block['subtype'] ?? null) === 'send'
                && ($block['amount'] ?? null) === $raw
                && $to === $address
                && (int) ($block['local_timestamp'] ?? 0) >= $notBefore) {
                return strtoupper($hash);
            }
        }

        return null;
    }

    private static function rpc(string $action, array $params): array
    {
        $response = Http::timeout(10)->asJson()->acceptJson()->post((string) sysConfig('nano_rpc_url'), ['action' => $action] + $params);
        $data = $response->json();
        if ($action === 'account_history' && is_array($data) && ($data['error'] ?? null) === 'Account not found') {
            return ['history' => []]; // not opened yet: its first payments are still receivable
        }
        if (! $response->ok() || ! is_array($data) || isset($data['error'])) {
            throw new \RuntimeException("$action: ".($data['error'] ?? 'HTTP '.$response->status()));
        }

        return $data;
    }

    /** A tag no Nano payment from the last few days uses, so amounts of open payments never collide. */
    private static function freeTag(): ?int
    {
        $used = [];
        Payment::where('url', 'like', 'nano:%')->where('created_at', '>=', now()->subDays(self::TAG_WINDOW_DAYS))->pluck('url')
            ->each(function ($url) use (&$used) {
                if ($parsed = self::parseUri((string) $url)) {
                    $used[(int) substr($parsed[1], -24, 6)] = true;
                }
            });

        for ($i = 0; $i < 20; $i++) {
            $tag = random_int(1, self::TAG_MAX);
            if (! isset($used[$tag])) {
                return $tag;
            }
        }
        for ($tag = 1; $tag <= self::TAG_MAX; $tag++) {
            if (! isset($used[$tag])) {
                return $tag;
            }
        }

        return null;
    }

    /** $xno rounded up to whole millionths, plus the tag in the 10^18 raw place. */
    public static function quoteRaw(float $xno, int $tag): string
    {
        $micro = (int) ceil(round($xno * 1000000, 6));
        $micro = max($micro, 1);

        return ($micro * 1000000 + $tag).str_repeat('0', 18);
    }

    public static function rawToXno(string $raw): string
    {
        $raw = ltrim($raw, '0');
        $raw = str_pad($raw, self::RAW_PER_XNO_DIGITS + 1, '0', STR_PAD_LEFT);
        $whole = substr($raw, 0, -self::RAW_PER_XNO_DIGITS);
        $fraction = rtrim(substr($raw, -self::RAW_PER_XNO_DIGITS), '0');

        return $fraction === '' ? $whole : "$whole.$fraction";
    }

    public static function paymentUri(string $address, string $raw): string
    {
        return "nano:$address?amount=$raw";
    }

    /** @return array{0: string, 1: string}|null [address, raw amount] */
    public static function parseUri(string $uri): ?array
    {
        if (! preg_match('/^nano:([a-z0-9_]+)\?amount=([0-9]{1,39})$/', $uri, $m)) {
            return null;
        }
        $address = self::normalizeAddress($m[1]);

        return $address === null ? null : [$address, $m[2]];
    }

    /** The address with the nano_ prefix when it is well formed, otherwise null. The checksum is the node's to judge. */
    public static function normalizeAddress(string $address): ?string
    {
        if (! preg_match('/^(?:nano|xrb)_([13][13456789abcdefghijkmnopqrstuwxyz]{59})$/', trim($address), $m)) {
            return null;
        }

        return 'nano_'.$m[1];
    }

    /** The shop address, once the node has confirmed its checksum (cached for a day), otherwise null. */
    private static function shopAddress(?callable $rpc = null): ?string
    {
        $address = self::normalizeAddress((string) sysConfig('nano_address'));
        if ($address === null) {
            return null;
        }
        if (cache()->get('nano_valid_'.$address)) {
            return $address;
        }

        try {
            $valid = (($rpc ?? self::rpc(...))('validate_account_number', ['account' => $address])['valid'] ?? null) === '1';
        } catch (Throwable $e) {
            Log::warning('【Nano】节点查询失败：'.$e->getMessage());

            return null;
        }
        if (! $valid) {
            return null;
        }
        cache()->put('nano_valid_'.$address, true, now()->addDay());

        return $address;
    }
}
