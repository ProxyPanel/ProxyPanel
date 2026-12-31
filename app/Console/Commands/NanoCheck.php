<?php

namespace App\Console\Commands;

use App\Models\Payment;
use App\Utils\Payments\Nano;
use Illuminate\Console\Command;

class NanoCheck extends Command
{
    protected $signature = 'nano:check {--limit=50 : Maximum pending payments per run}';

    protected $description = 'Mark pending Nano (XNO) payments paid once the node shows a confirmed send of the exact amount';

    public function handle(): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 500]]);
        if ($limit === false) {
            $this->error('Limit must be 1..500');

            return self::FAILURE;
        }

        $paid = 0;
        Payment::whereStatus(0)->where('url', 'like', 'nano:%')->oldest()->limit($limit)->get()
            ->each(function (Payment $payment) use (&$paid) {
                if (Nano::check($payment)) {
                    $paid++;
                }
            });
        $this->info("Nano payments marked paid: $paid");

        return self::SUCCESS;
    }
}
