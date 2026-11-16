<?php

namespace Dashed\DashedEcommerceChannable\Commands;

use Throwable;
use Illuminate\Console\Command;
use Dashed\DashedEcommerceCore\Models\Product;
use Dashed\DashedCore\Models\Customsetting;
use Dashed\DashedEcommerceChannable\Classes\DailyTask;
use Dashed\DashedEcommerceChannable\Classes\Channable;
use Dashed\DashedEcommerceChannable\Classes\FeedExclusions;

class SyncStockFromChannableCommand extends Command
{
    public const TASK_TYPE = 'channable-stock';

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'channable:sync-stock';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Sync stock with Channable';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle()
    {
        if (Customsetting::get('channable_stock_sync_enabled', null, 0) && Channable::isConnected()) {
            // Elk kwartier, dus één regel per dag in het takenicoon.
            $task = DailyTask::available()
                ? DailyTask::start(
                    self::TASK_TYPE,
                    __('Voorraad naar Channable sturen'),
                    rescue(fn () => FeedExclusions::apply(Product::publicShowable())->count(), null, report: false),
                )
                : null;

            try {
                Channable::syncStock(fn (int $products) => $task?->advance($products));
            } catch (Throwable $e) {
                $task?->fail($e);

                throw $e;
            }

            $task?->finish(__(':aantal producten naar Channable gestuurd.', ['aantal' => $task->done]));
        }
    }
}
