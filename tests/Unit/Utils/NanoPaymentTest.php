<?php

namespace Tests\Unit\Utils;

use App\Models\Goods;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Utils\Payments\Nano;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Nano：按唯一金额对账，只认已确认、打到本店账户、在支付单之后发出的转账。
 */
class NanoPaymentTest extends TestCase
{
    use DatabaseTransactions;

    private const SHOP = 'nano_3t6k35gi95xu6tergt6p69ck76ogmitsa8mnijtpxm9fkcm736xtoncuohr3';

    private const OTHER = 'nano_1111111111111111111111111111111111111111111111111111hifc8npp';

    private const HASH = '991CF190094C00F0B68E2E5F75F6BEE95A2E0BD93CEAA4A6734DB9F19B728948';

    public function test_address_format(): void
    {
        $this->assertSame(self::SHOP, Nano::normalizeAddress(self::SHOP));
        $this->assertSame(self::SHOP, Nano::normalizeAddress('xrb_'.substr(self::SHOP, 5)));
        $this->assertNull(Nano::normalizeAddress(substr(self::SHOP, 0, -1)), 'too short');
        $this->assertNull(Nano::normalizeAddress('nano_2'.substr(self::SHOP, 6)), 'must start with 1 or 3');
        $this->assertNull(Nano::normalizeAddress(substr(self::SHOP, 0, -1).'0'), 'not in the Nano alphabet');
        $this->assertNull(Nano::normalizeAddress('0x52908400098527886E0F7030069857D2E4169EE7'));
    }

    public function test_quote_has_at_most_six_decimals_and_carries_the_tag(): void
    {
        $raw = Nano::quoteRaw(1.2345674, 42);

        $this->assertSame('1235042'.str_repeat('0', 24), $raw);
        $this->assertSame('1.235042', Nano::rawToXno($raw), 'typeable by hand and sendable from an exchange');
        $this->assertSame('1.234999', Nano::rawToXno(Nano::quoteRaw(1.234, 999)));
        $this->assertSame('0.001001', Nano::rawToXno(Nano::quoteRaw(0.0, 1)), 'never a zero amount');
        $this->assertSame('45', Nano::rawToXno('45'.str_repeat('0', 30)));
    }

    public function test_uri_round_trip(): void
    {
        $raw = Nano::quoteRaw(3.5, 7);
        $uri = Nano::paymentUri(self::SHOP, $raw);

        $this->assertSame([self::SHOP, $raw], Nano::parseUri($uri));
        $this->assertNull(Nano::parseUri('nano:'.self::SHOP.'?amount=1.5'));
        $this->assertNull(Nano::parseUri('bitcoin:'.self::SHOP.'?amount=1'));
    }

    public function test_finds_a_confirmed_receivable_send(): void
    {
        $raw = Nano::quoteRaw(2, 9);

        $this->assertSame(self::HASH, Nano::findPayment(self::SHOP, $raw, 1000, $this->node($raw)));
    }

    public function test_finds_a_send_the_wallet_already_received(): void
    {
        $raw = Nano::quoteRaw(2, 9);
        $rpc = $this->node($raw, receivable: false, history: [
            ['type' => 'receive', 'subtype' => 'receive', 'amount' => $raw, 'link' => self::HASH],
        ]);

        $this->assertSame(self::HASH, Nano::findPayment(self::SHOP, $raw, 1000, $rpc));
    }

    public function test_refuses_wrong_amount_unconfirmed_old_or_misdirected_sends(): void
    {
        $raw = Nano::quoteRaw(2, 9);
        $other = Nano::quoteRaw(2, 10);

        $this->assertNull(Nano::findPayment(self::SHOP, $other, 1000, $this->node($raw)), 'another payment\'s amount');
        $this->assertNull(Nano::findPayment(self::SHOP, $raw, 1000, $this->node($raw, block: ['confirmed' => 'false'])), 'unconfirmed');
        $this->assertNull(Nano::findPayment(self::SHOP, $raw, 5000, $this->node($raw)), 'sent before the payment existed');
        $this->assertNull(Nano::findPayment(self::SHOP, $raw, 1000, $this->node($raw, block: ['contents' => ['link_as_account' => self::OTHER]])), 'paid to another account');
        $this->assertNull(Nano::findPayment(self::SHOP, $raw, 1000, $this->node($raw, block: ['subtype' => 'receive'])), 'not a send');
    }

    public function test_check_marks_the_payment_paid_once(): void
    {
        [$payment, $raw] = $this->pendingPayment();
        $rpc = $this->node($raw, timestamp: $payment->created_at->getTimestamp());

        $this->assertTrue(Nano::check($payment, $rpc));
        $this->assertSame(2, (int) Order::find($payment->order_id)->status);
        $this->assertFalse(Nano::check($payment->refresh(), $rpc), 'a paid payment is not checked again');
    }

    public function test_check_leaves_an_unpaid_payment_pending(): void
    {
        [$payment] = $this->pendingPayment();
        $rpc = $this->node(Nano::quoteRaw(99, 1), timestamp: $payment->created_at->getTimestamp());

        $this->assertFalse(Nano::check($payment, $rpc));
        $this->assertSame(0, (int) Order::find($payment->order_id)->status);
    }

    public function test_check_pays_into_an_account_that_was_never_opened(): void
    {
        [$payment, $raw] = $this->pendingPayment();
        config(['settings.nano_rpc_url' => 'https://node.example/rpc']);
        $sentAt = (string) $payment->created_at->getTimestamp();
        Http::fake(['node.example/*' => function ($request) use ($raw, $sentAt) {
            return Http::response(match ($request->data()['action']) {
                'receivable' => ['blocks' => [self::HASH => ['amount' => $raw, 'source' => self::OTHER]]],
                'account_history' => ['error' => 'Account not found'],
                'blocks_info' => ['blocks' => [self::HASH => ['amount' => $raw, 'confirmed' => 'true', 'subtype' => 'send', 'local_timestamp' => $sentAt, 'contents' => ['link_as_account' => self::SHOP]]]],
            });
        }]);

        $this->assertTrue(Nano::check($payment));
        $this->assertSame(2, (int) Order::find($payment->order_id)->status);
    }

    public function test_check_survives_a_node_error(): void
    {
        [$payment] = $this->pendingPayment();
        $rpc = static fn () => throw new \RuntimeException('node down');

        $this->assertFalse(Nano::check($payment, $rpc));
        $this->assertSame(0, (int) Order::find($payment->order_id)->status);
    }

    public function test_purchase_quotes_a_unique_amount_in_xno(): void
    {
        config(['settings.nano_address' => self::SHOP]);
        config(['settings.standard_currency' => 'USD']);
        cache()->flush();
        config(['settings.nano_rpc_url' => 'https://node.example/rpc']);
        Http::fake([
            'cdn.jsdelivr.net/*' => Http::response(['date' => '2026-12-28', 'usd' => ['xno' => 4.75]]),
            'node.example/*' => Http::response(['valid' => '1']),
        ]);

        $user = $this->user();
        $this->actingAs($user);
        $first = $this->purchase($user, 6);
        $second = $this->purchase($user, 6);

        [$address, $raw] = Nano::parseUri($first->url);
        $this->assertSame(self::SHOP, $address);
        $this->assertStringStartsWith('28.5', Nano::rawToXno($raw), '6 USD at 4.75 XNO per USD');
        $this->assertNotSame($first->url, $second->url, 'two open payments never share an amount');
        $this->assertMatchesRegularExpression('/^28\.5[0-9]{0,5}$/', Nano::rawToXno($raw), 'six decimals at most');
    }

    public function test_purchase_refuses_an_address_the_node_rejects(): void
    {
        config(['settings.nano_address' => self::SHOP]);
        config(['settings.nano_rpc_url' => 'https://node.example/rpc']);
        config(['settings.standard_currency' => 'USD']);
        cache()->flush();
        Http::fake([
            'cdn.jsdelivr.net/*' => Http::response(['usd' => ['xno' => 4.75]]),
            'node.example/*' => Http::response(['valid' => '0']),
        ]);
        $user = $this->user();
        $this->actingAs($user);
        $order = $this->order($user, 6);
        $count = Payment::count();

        $data = (new Nano)->purchase(Request::create('/', 'POST', ['id' => $order->id, 'amount' => 6]))->getData(true);

        $this->assertSame('fail', $data['status']);
        $this->assertSame($count, Payment::count(), 'no payment is created');
        Http::assertSent(fn ($request) => ($request->data()['action'] ?? null) === 'validate_account_number' && ($request->data()['account'] ?? null) === self::SHOP);
    }

    public function test_checkout_page_shows_the_exact_amount_and_address(): void
    {
        [$payment, $raw] = $this->pendingPayment();
        $this->actingAs(User::find($payment->user_id));

        $this->get(route('nano.checkout', ['trade_no' => $payment->trade_no]))
            ->assertOk()
            ->assertSee(Nano::rawToXno($raw).' XNO')
            ->assertSee(self::SHOP);
    }

    /** A fake node: one send of $raw to the shop, block fields overridable. */
    private function node(string $raw, bool $receivable = true, array $history = [], array $block = [], int $timestamp = 2000): callable
    {
        $info = array_replace_recursive([
            'amount' => $raw,
            'confirmed' => 'true',
            'subtype' => 'send',
            'local_timestamp' => (string) $timestamp,
            'contents' => ['link_as_account' => self::SHOP],
        ], $block);

        return static function (string $action, array $params) use ($raw, $receivable, $history, $info) {
            return match ($action) {
                'receivable' => ['blocks' => $receivable ? [self::HASH => ['amount' => $raw, 'source' => self::OTHER]] : ''],
                'account_history' => ['history' => $history],
                'blocks_info' => ['blocks' => in_array(self::HASH, $params['hashes'], true) ? [self::HASH => $info] : []],
            };
        };
    }

    private function pendingPayment(): array
    {
        $user = $this->user();
        $order = $this->order($user, 6);
        $raw = Nano::quoteRaw(28.5, random_int(1, 999));
        $payment = Payment::create([
            'trade_no' => 'NANO'.strtoupper(uniqid()),
            'user_id' => $user->id,
            'order_id' => $order->id,
            'amount' => 6,
            'qr_code' => 1,
            'url' => Nano::paymentUri(self::SHOP, $raw),
        ]);

        return [$payment->refresh(), $raw];
    }

    private function purchase(User $user, int $amount): Payment
    {
        $order = $this->order($user, $amount);
        $data = (new Nano)->purchase(Request::create('/', 'POST', ['id' => $order->id, 'amount' => $amount]))->getData(true);
        $this->assertSame('success', $data['status']);

        return Payment::whereOrderId($order->id)->firstOrFail();
    }

    private function user(): User
    {
        return User::create([
            'username' => 'nano-'.uniqid().'@example.com',
            'passwd' => bcrypt('secret-123'),
            'port' => random_int(20000, 65000),
        ]);
    }

    private function order(User $user, int $amount): Order
    {
        $goods = Goods::create(['name' => 'Nano test', 'type' => 1, 'price' => $amount, 'traffic' => 1, 'status' => 1]);

        return Order::create([
            'sn' => 'NA'.strtoupper(substr(uniqid(), -8)),
            'user_id' => $user->id,
            'goods_id' => $goods->id,
            'amount' => $amount,
            'origin_amount' => $amount,
            'status' => 0,
            'pay_way' => 'nano',
        ]);
    }
}
