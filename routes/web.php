<?php

use App\Http\Controllers\AdminAnalysisHistoricalPricesController;
use App\Http\Controllers\AdminAnalysisTrendsController;
use App\Http\Controllers\AdminAuthController;
use App\Http\Controllers\AdminCloudwaysController;
use App\Http\Controllers\AdminCloudwaysOperationController;
use App\Http\Controllers\AdminDashboardBitstampController;
use App\Http\Controllers\AdminDashboardMarketDataTestController;
use App\Http\Controllers\AdminDashboardPreciousMetalsController;
use App\Http\Controllers\AdminDashboardVersionController;
use App\Http\Controllers\AdminDataController;
use App\Http\Controllers\AdminDepotController;
use App\Http\Controllers\AdminDepotHoldingController;
use App\Http\Controllers\AdminDepotStockPeriodController;
use App\Http\Controllers\AdminDepotTransactionController;
use App\Http\Controllers\AdminDepotYearArchiveController;
use App\Http\Controllers\AdminHistoricalPriceRowsController;
use App\Http\Controllers\AdminIndexWatchItemController;
use App\Http\Controllers\AdminInfoController;
use App\Http\Controllers\AdminMarketDailyHistoryController;
use App\Http\Controllers\AdminPerformanceConsistencyController;
use App\Http\Controllers\AdminPriceRefreshSettingsController;
use App\Http\Controllers\AdminProfileController;
use App\Http\Controllers\AdminQueueStatusController;
use App\Http\Controllers\AdminRoleController;
use App\Http\Controllers\AdminStockAiResearchBatchController;
use App\Http\Controllers\AdminStockAiResearchController;
use App\Http\Controllers\AdminStockHistoricalPriceController;
use App\Http\Controllers\AdminStockSearchController;
use App\Http\Controllers\AdminStockTradingTimeHealthCheckController;
use App\Http\Controllers\AdminStockTradingTimeRepairController;
use App\Http\Controllers\AdminTestsController;
use App\Http\Controllers\AdminUiPreferencesController;
use App\Http\Controllers\AdminUserController;
use App\Http\Controllers\AdminV2IndexEodhdSyncController;
use App\Http\Controllers\AdminV2IndexEodhdSyncSettingsController;
use App\Http\Controllers\AdminV2IndexRealtimeSyncController;
use App\Http\Controllers\AdminV2StockEodhdSyncController;
use App\Http\Controllers\PublicMarketDataController;
use App\Http\Middleware\BlockPaidMarketDataRequests;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

$statelessPublicMiddleware = [
    EncryptCookies::class,
    AddQueuedCookiesToResponse::class,
    StartSession::class,
    ShareErrorsFromSession::class,
    PreventRequestForgery::class,
];

Route::view('/', 'homepage')
    ->withoutMiddleware($statelessPublicMiddleware)
    ->name('homepage');

Route::get('/indices', [PublicMarketDataController::class, 'indices'])
    ->withoutMiddleware($statelessPublicMiddleware)
    ->name('indices');

// Retain the public URL for frontend compatibility, but derive its sign only from public market data.
Route::get('/depot-sum-sign', [PublicMarketDataController::class, 'marketSign'])
    ->withoutMiddleware($statelessPublicMiddleware)
    ->name('depot-sum-sign');

Route::view('/admin/login', 'app')->name('admin.login');

Route::post('/admin/login-code', [AdminAuthController::class, 'requestCode'])
    ->middleware(['guest', 'throttle:admin.login-code.request'])
    ->name('admin.login-code');

Route::post('/admin/verify-code', [AdminAuthController::class, 'verifyCode'])
    ->middleware(['guest', 'throttle:admin.login-code.verify'])
    ->name('admin.verify-code');

Route::post('/admin/password-login', [AdminAuthController::class, 'passwordLogin'])
    ->middleware(['guest', 'throttle:admin.password-login'])
    ->name('admin.password-login');

Route::middleware(['auth', 'auth.session', 'role:admin|super_admin'])->group(function (): void {
    Route::get('/admin/data/performance-consistency', [AdminPerformanceConsistencyController::class, 'show']);
    Route::post('/admin/data/performance-consistency', [AdminPerformanceConsistencyController::class, 'store']);
    Route::post('/admin/dashboard/tests/deutsche-boerse', [AdminDashboardMarketDataTestController::class, 'store'])
        ->middleware(['throttle:admin.costly-operation', 'throttle:10,1'])
        ->name('admin.dashboard.tests.deutscheBoerse');
    Route::view('/admin', 'app')->name('admin.dashboard');
    Route::view('/admin/dashboard', 'app')->name('admin.dashboard.view');
    Route::view('/admin/profile', 'app')->name('admin.profile.view');
    Route::view('/admin/menu/roles', 'app')
        ->middleware('role:super_admin')
        ->name('admin.menu.roles');
    Route::view('/admin/menu/cloudways', 'app')
        ->middleware('role:super_admin')
        ->name('admin.menu.cloudways');
    Route::view('/admin/menu/data/cloudways', 'app')
        ->middleware('role:super_admin')
        ->name('admin.menu.data.cloudways');
    Route::view('/admin/menu/depots', 'app')->name('admin.menu.depots');
    Route::view('/admin/menu/{adminSection}/{adminSubSection?}/{adminDataType?}', 'app')
        ->where([
            'adminSection' => '(?!updates$)[A-Za-z0-9_-]+',
            'adminSubSection' => '[A-Za-z0-9_-]+',
            'adminDataType' => '[A-Za-z0-9_-]+',
        ])
        ->name('admin.menu');
    Route::get('/admin/me', [AdminAuthController::class, 'me'])->name('admin.me');
    Route::get('/admin/dashboard/version', [AdminDashboardVersionController::class, 'show'])->name('admin.dashboard.version.show');
    Route::get('/admin/dashboard/bitstamp', [AdminDashboardBitstampController::class, 'show'])->name('admin.dashboard.bitstamp.show');
    Route::get('/admin/dashboard/precious-metals', [AdminDashboardPreciousMetalsController::class, 'show'])->name('admin.dashboard.preciousMetals.show');
    Route::get('/admin/dashboard/performance', [AdminDepotTransactionController::class, 'dailyPerformance'])->name('admin.dashboard.performance.show');
    Route::post('/admin/dashboard/performance/repair', [AdminDepotTransactionController::class, 'repairPerformance'])
        ->middleware('throttle:admin.costly-operation')->name('admin.dashboard.performance.repair');
    Route::get('/admin/dashboard/performance/repair/{runId}', [AdminDepotTransactionController::class, 'performanceRepairStatus'])
        ->whereUuid('runId')->name('admin.dashboard.performance.repair.status');
    Route::get('/admin/dashboard/ai/stock-researches', [AdminStockAiResearchController::class, 'index'])->name('admin.dashboard.ai.stockResearches.index');
    Route::post('/admin/dashboard/ai/stock-researches', [AdminStockAiResearchBatchController::class, 'store'])
        ->middleware('throttle:admin.costly-operation')
        ->name('admin.dashboard.ai.stockResearches.batch.store');
    Route::post('/admin/dashboard/ai/stocks/{stockHolding}/researches', [AdminStockAiResearchController::class, 'store'])
        ->middleware('throttle:admin.costly-operation')
        ->name('admin.dashboard.ai.stockResearches.store');
    Route::get('/admin/dashboard/ai/stocks/{stockHolding}/researches/{stockAiResearch}', [AdminStockAiResearchController::class, 'show'])->name('admin.dashboard.ai.stockResearches.show');
    Route::get('/admin/infos', [AdminInfoController::class, 'show'])->name('admin.infos.show');
    Route::get('/admin/depots', [AdminDepotController::class, 'index'])->name('admin.depots.index');
    Route::get('/admin/depots/active', [AdminDepotController::class, 'active'])->name('admin.depots.active');
    Route::prefix('/admin/depot-year-archive')->name('admin.depotYearArchive.')->controller(AdminDepotYearArchiveController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/{depot}', 'years')->whereNumber('depot')->name('years');
        Route::get('/{depot}/{year}', 'show')->where(['depot' => '[0-9]+', 'year' => '[1-9][0-9]{3}'])->name('show');
        Route::middleware(['role:super_admin', 'throttle:admin.costly-operation'])->group(function (): void {
            Route::post('/{depot}/{year}/prepare', 'prepare')->where(['depot' => '[0-9]+', 'year' => '[1-9][0-9]{3}'])->name('prepare');
            Route::post('/{depot}/{year}/approve', 'approve')->where(['depot' => '[0-9]+', 'year' => '[1-9][0-9]{3}'])->name('approve');
        });
    });
    Route::get('/admin/price-refresh-settings', [AdminPriceRefreshSettingsController::class, 'show'])->name('admin.price-refresh-settings.show');
    Route::patch('/admin/price-refresh-settings', [AdminPriceRefreshSettingsController::class, 'update'])
        ->middleware('throttle:admin.costly-operation')
        ->name('admin.price-refresh-settings.update');
    Route::patch('/admin/index-price-refresh-settings', [AdminPriceRefreshSettingsController::class, 'updateIndex'])->name('admin.index-price-refresh-settings.update');
    Route::patch('/admin/intraday-backfill-settings', [AdminPriceRefreshSettingsController::class, 'updateIntradayBackfill'])->name('admin.intraday-backfill-settings.update');
    Route::patch('/admin/end-of-day-data-update-settings', [AdminPriceRefreshSettingsController::class, 'updateEndOfDayData'])->name('admin.end-of-day-data-update-settings.update');
    Route::patch('/admin/index-data-update-settings', [AdminPriceRefreshSettingsController::class, 'updateIndexData'])->name('admin.index-data-update-settings.update');
    Route::post('/admin/intraday-backfill/run', [AdminPriceRefreshSettingsController::class, 'runIntradayBackfill'])
        ->middleware('throttle:admin.costly-operation')
        ->name('admin.intraday-backfill.run');
    Route::get('/admin/intraday-backfill/{refreshId}', [AdminPriceRefreshSettingsController::class, 'intradayBackfillStatus'])->name('admin.intraday-backfill.status');
    Route::get('/admin/ui-preferences', [AdminUiPreferencesController::class, 'show'])->name('admin.ui-preferences.show');
    Route::patch('/admin/ui-preferences', [AdminUiPreferencesController::class, 'update'])->name('admin.ui-preferences.update');
    Route::post('/admin/depots', [AdminDepotController::class, 'store'])->name('admin.depots.store');
    Route::patch('/admin/depots/{depot}', [AdminDepotController::class, 'update'])->name('admin.depots.update');
    Route::patch('/admin/depots/{depot}/activate', [AdminDepotController::class, 'activate'])->name('admin.depots.activate');
    Route::get('/admin/depot-transactions', [AdminDepotTransactionController::class, 'index'])->name('admin.depot-transactions.index');
    Route::get('/admin/depot-stocks/{period}', [AdminDepotStockPeriodController::class, 'index'])
        ->whereIn('period', ['actual-year', 'last-year', '4-ever'])
        ->name('admin.depot-stocks.period.index');
    Route::patch('/admin/depot-transactions/{depotTransaction}', [AdminDepotTransactionController::class, 'update'])->name('admin.depot-transactions.update');
    Route::patch('/admin/depot-transactions/{depotTransaction}/date', [AdminDepotTransactionController::class, 'updateDate'])->name('admin.depot-transactions.date.update');
    Route::post('/admin/depot-transactions/cash', [AdminDepotTransactionController::class, 'storeCash'])->name('admin.depot-transactions.cash.store');
    Route::post('/admin/depot-transactions/stocks', [AdminDepotTransactionController::class, 'storeStock'])->name('admin.depot-transactions.stocks.store');
    Route::get('/admin/watchlist/holdings', [AdminDepotHoldingController::class, 'index'])->name('admin.watchlist.holdings.index');
    Route::get('/admin/analysis/trends', AdminAnalysisTrendsController::class)->name('admin.analysis.trends');
    Route::get('/admin/analysis/holdings/{holding}/historical-prices', AdminAnalysisHistoricalPricesController::class)->name('admin.analysis.holdings.historical-prices');
    Route::post('/admin/watchlist/holdings/charts', [AdminDepotHoldingController::class, 'index'])
        ->middleware('throttle:admin.costly-operation')
        ->name('admin.watchlist.holdings.charts');
    Route::get('/admin/watchlist/holdings/{holding}/intraday-candles/coverage', [AdminStockHistoricalPriceController::class, 'intradayCoverage'])->name('admin.watchlist.holdings.intraday-candles.coverage');
    Route::get('/admin/watchlist/holdings/{holding}/intraday-refresh/{kind}', [AdminDepotHoldingController::class, 'intradayRefreshStatus'])
        ->whereIn('kind', ['samples', 'detail'])
        ->name('admin.watchlist.holdings.intraday-refresh');
    Route::get('/admin/watchlist/holdings/{holding}/realtime-prices/latest', [AdminDepotHoldingController::class, 'latestRealtimePrices'])->name('admin.watchlist.holdings.realtime-prices.latest');
    Route::post('/admin/watchlist/holdings/{holding}/price/reload', [AdminDepotHoldingController::class, 'reloadPrice'])
        ->middleware('throttle:admin.costly-operation')
        ->name('admin.watchlist.holdings.price.reload');
    Route::post('/admin/watchlist/holdings/{holding}/daily-history', AdminMarketDailyHistoryController::class)
        ->middleware('throttle:admin.costly-operation')->name('admin.watchlist.holdings.daily-history');
    Route::get('/admin/watchlist/holdings/{holding}/intraday-candles/latest-days', [AdminDepotHoldingController::class, 'latestIntradayCandles'])->name('admin.watchlist.holdings.intraday-candles.latest-days');
    Route::get('/admin/watchlist/holdings/{holding}/end-of-day-prices/latest-days', [AdminDepotHoldingController::class, 'latestEndOfDayPrices'])->name('admin.watchlist.holdings.end-of-day-prices.latest-days');
    Route::post('/admin/watchlist/holdings/{holding}/intraday-candles', [AdminDepotHoldingController::class, 'intradayCandles'])
        ->middleware('throttle:admin.costly-operation')
        ->name('admin.watchlist.holdings.intraday-candles');
    Route::get('/admin/watchlist/exchange-trading-times', [AdminDepotHoldingController::class, 'exchangeTradingTimes'])->name('admin.watchlist.exchange-trading-times');
    Route::get('/admin/watchlist/holdings/pdf', [AdminDepotHoldingController::class, 'exportPdf'])->name('admin.watchlist.holdings.pdf');
    Route::get('/admin/index-watch-items', [AdminIndexWatchItemController::class, 'index'])->name('admin.index-watch-items.index');
    Route::get('/admin/index-watch-items/refresh-free', [AdminIndexWatchItemController::class, 'refreshFreeStatus'])->name('admin.index-watch-items.refresh-free.status');
    Route::post('/admin/index-watch-items/refresh-free', [AdminIndexWatchItemController::class, 'refreshFree'])
        ->middleware('throttle:admin.costly-operation')
        ->name('admin.index-watch-items.refresh-free');
    Route::post('/admin/index-watch-items/{indexWatchItem}/prices/ensure', [AdminIndexWatchItemController::class, 'ensurePrices'])
        ->middleware(BlockPaidMarketDataRequests::class)
        ->middleware('throttle:admin.costly-operation')
        ->name('admin.index-watch-items.prices.ensure');
    Route::get('/admin/index-watch-items/{indexWatchItem}/prices/refresh', [AdminIndexWatchItemController::class, 'ensurePrices'])
        ->middleware(BlockPaidMarketDataRequests::class)
        ->name('admin.index-watch-items.prices.refresh');
    Route::post('/admin/watchlist/holdings', [AdminDepotHoldingController::class, 'store'])->name('admin.watchlist.holdings.store');
    Route::post('/admin/index-watch-items', [AdminIndexWatchItemController::class, 'store'])
        ->middleware('throttle:admin.costly-operation')
        ->name('admin.index-watch-items.store');
    Route::delete('/admin/index-watch-items/{indexWatchItem}', [AdminIndexWatchItemController::class, 'destroy'])->name('admin.index-watch-items.destroy');
    Route::post('/admin/v2/indices/eodhd-sync', [AdminV2IndexEodhdSyncController::class, 'store'])
        ->middleware(BlockPaidMarketDataRequests::class)
        ->middleware('throttle:admin.costly-operation')
        ->name('admin.v2.indices.eodhdSync.store');
    Route::get('/admin/v2/indices/eodhd-sync/{indexEodhdSyncRun}', [AdminV2IndexEodhdSyncController::class, 'show'])->name('admin.v2.indices.eodhdSync.show');
    Route::get('/admin/v2/indices/eodhd-sync-settings', [AdminV2IndexEodhdSyncSettingsController::class, 'show'])->name('admin.v2.indices.eodhdSyncSettings.show');
    Route::patch('/admin/v2/indices/eodhd-sync-settings', [AdminV2IndexEodhdSyncSettingsController::class, 'update'])->name('admin.v2.indices.eodhdSyncSettings.update');
    Route::post('/admin/v2/indices/realtime-sync', [AdminV2IndexRealtimeSyncController::class, 'store'])
        ->middleware(BlockPaidMarketDataRequests::class)
        ->middleware('throttle:admin.costly-operation')
        ->name('admin.v2.indices.realtimeSync.store');
    Route::get('/admin/v2/stocks/eodhd-sync', [AdminV2StockEodhdSyncController::class, 'index'])->name('admin.v2.stocks.eodhdSync.index');
    Route::post('/admin/v2/stocks/eodhd-sync', [AdminV2StockEodhdSyncController::class, 'store'])
        ->middleware(BlockPaidMarketDataRequests::class)
        ->middleware('throttle:admin.costly-operation')
        ->name('admin.v2.stocks.eodhdSync.store');
    Route::get('/admin/v2/stocks/eodhd-sync/{stockEodhdSyncRun}', [AdminV2StockEodhdSyncController::class, 'show'])->name('admin.v2.stocks.eodhdSync.show');
    Route::post('/admin/watchlist/holdings/refresh-prices', [AdminDepotHoldingController::class, 'refreshPrices'])
        ->middleware('throttle:admin.costly-operation')
        ->name('admin.watchlist.holdings.refresh-prices');
    Route::get('/admin/watchlist/holdings/refresh-prices/{refreshId}', [AdminDepotHoldingController::class, 'refreshPriceStatus'])->name('admin.watchlist.holdings.refresh-prices.status');
    Route::get('/admin/queue/status', [AdminQueueStatusController::class, 'show'])->name('admin.queue.status');
    Route::post('/admin/queue/clear', [AdminQueueStatusController::class, 'clear'])->name('admin.queue.clear');
    Route::get('/admin/tests/options', [AdminTestsController::class, 'options'])->name('admin.tests.options');
    Route::post('/admin/tests/stocks/{holding}/intraday', [AdminTestsController::class, 'intraday'])
        ->middleware('throttle:admin.costly-operation')
        ->name('admin.tests.stocks.intraday');
    Route::post('/admin/tests/tickers', [AdminTestsController::class, 'tickers'])
        ->middleware(BlockPaidMarketDataRequests::class)
        ->middleware('throttle:admin.costly-operation')
        ->name('admin.tests.tickers');
    Route::post('/admin/tests/exchanges', [AdminTestsController::class, 'exchanges'])
        ->middleware(BlockPaidMarketDataRequests::class)
        ->middleware('throttle:admin.costly-operation')
        ->name('admin.tests.exchanges');
    Route::get('/admin/data/exchanges', [AdminDataController::class, 'exchanges'])->name('admin.data.exchanges');
    Route::post('/admin/data/exchanges/reload', [AdminDataController::class, 'reload'])
        ->middleware(BlockPaidMarketDataRequests::class)
        ->middleware('throttle:admin.costly-operation')
        ->name('admin.data.exchanges.reload');
    Route::get('/admin/data/exchanges/reload/{refreshId}', [AdminDataController::class, 'reloadStatus'])->name('admin.data.exchanges.reload.status');
    Route::get('/admin/data/realtime/latest', [AdminDataController::class, 'latestRealtimePrices'])->name('admin.data.realtime.latest');
    Route::get('/admin/data/health/stock-trading-times', [AdminStockTradingTimeHealthCheckController::class, 'show'])->name('admin.data.health.stockTradingTimes.show');
    Route::post('/admin/data/health/stock-trading-times', [AdminStockTradingTimeHealthCheckController::class, 'store'])->name('admin.data.health.stockTradingTimes.store');
    Route::post('/admin/data/health/stock-trading-times/repair', AdminStockTradingTimeRepairController::class)
        ->middleware(BlockPaidMarketDataRequests::class)
        ->middleware('throttle:admin.costly-operation')
        ->name('admin.data.health.stockTradingTimes.repair');
    Route::post('/admin/data/realtime/sync', [AdminDataController::class, 'syncRealtime'])
        ->middleware('throttle:admin.costly-operation')
        ->name('admin.data.realtime.sync');
    Route::post('/admin/data/end-of-day/sync', [AdminDataController::class, 'syncEndOfDay'])
        ->middleware(BlockPaidMarketDataRequests::class)
        ->middleware('throttle:admin.costly-operation')
        ->name('admin.data.endOfDay.sync');
    Route::post('/admin/data/indices/sync', [AdminDataController::class, 'syncIndices'])
        ->middleware(BlockPaidMarketDataRequests::class)
        ->middleware('throttle:admin.costly-operation')
        ->name('admin.data.indices.sync');
    Route::post('/admin/data/indices/historical/sync', [AdminDataController::class, 'syncIndexHistorical'])
        ->middleware(BlockPaidMarketDataRequests::class)
        ->middleware('throttle:admin.costly-operation')
        ->name('admin.data.indices.historical.sync');
    Route::post('/admin/data/historical/sync', [AdminDataController::class, 'syncHistorical'])
        ->middleware('throttle:admin.costly-operation')
        ->name('admin.data.historical.sync');
    Route::get('/admin/data/intraday', [AdminDataController::class, 'intraday'])->name('admin.data.intraday');
    Route::post('/admin/data/intraday/reload', [AdminDataController::class, 'reloadIntraday'])
        ->middleware('throttle:admin.costly-operation')
        ->name('admin.data.intraday.reload');
    Route::get('/admin/data/intraday/reload/{refreshId}', [AdminDataController::class, 'reloadIntradayStatus'])->name('admin.data.intraday.reload.status');
    Route::get('/admin/data/repair', [AdminDataController::class, 'repair'])->name('admin.data.repair');
    Route::post('/admin/data/repair/end-of-day', [AdminDataController::class, 'repairEndOfDay'])
        ->middleware(BlockPaidMarketDataRequests::class)
        ->middleware('throttle:admin.costly-operation')
        ->name('admin.data.repair.endOfDay');
    Route::post('/admin/data/repair/end-of-day/{holding}', [AdminDataController::class, 'repairEndOfDayStock'])
        ->middleware(BlockPaidMarketDataRequests::class)
        ->middleware('throttle:admin.costly-operation')
        ->name('admin.data.repair.endOfDay.stock');
    Route::post('/admin/data/repair/historical-data', [AdminDataController::class, 'repairHistoricalData'])
        ->middleware('throttle:admin.costly-operation')
        ->name('admin.data.repair.historicalData');
    Route::post('/admin/data/repair/historical-data/{holding}', [AdminDataController::class, 'repairHistoricalDataStock'])
        ->middleware('throttle:admin.costly-operation')
        ->name('admin.data.repair.historicalData.stock');
    Route::get('/admin/watchlist/holdings/historical-prices/coverage', [AdminStockHistoricalPriceController::class, 'coverage'])->name('admin.watchlist.holdings.historical-prices.coverage');
    Route::post('/admin/watchlist/holdings/historical-prices/ensure', [AdminStockHistoricalPriceController::class, 'ensure'])
        ->middleware(BlockPaidMarketDataRequests::class)
        ->middleware('throttle:admin.costly-operation')
        ->name('admin.watchlist.holdings.historical-prices.ensure');
    Route::get('/admin/watchlist/holdings/historical-price-rows', [AdminHistoricalPriceRowsController::class, 'show'])
        ->name('admin.watchlist.holdings.historical-price-rows.show');
    Route::post('/admin/watchlist/holdings/historical-price-rows', [AdminHistoricalPriceRowsController::class, 'store'])
        ->middleware(BlockPaidMarketDataRequests::class)
        ->middleware('throttle:admin.costly-operation')
        ->name('admin.watchlist.holdings.historical-price-rows.store');
    Route::patch('/admin/watchlist/holdings/{holding}', [AdminDepotHoldingController::class, 'update'])->name('admin.watchlist.holdings.update');
    Route::patch('/admin/watchlist/holdings/{holding}/flatex-price', [AdminDepotHoldingController::class, 'updateFlatexPrice'])->name('admin.watchlist.holdings.flatex-price');
    Route::delete('/admin/watchlist/holdings/{holding}', [AdminDepotHoldingController::class, 'destroy'])->name('admin.watchlist.holdings.destroy');
    Route::get('/admin/active-depot/holdings', [AdminDepotHoldingController::class, 'index'])->name('admin.active-depot.holdings.index');
    Route::get('/admin/active-depot/{depot}/holdings/{holding}/history', [AdminDepotHoldingController::class, 'history'])
        ->name('admin.active-depot.holdings.history');
    Route::get('/admin/active-depot/exchange-trading-times', [AdminDepotHoldingController::class, 'exchangeTradingTimes'])->name('admin.active-depot.exchange-trading-times');
    Route::get('/admin/active-depot/holdings/pdf', [AdminDepotHoldingController::class, 'exportPdf'])->name('admin.active-depot.holdings.pdf');
    Route::post('/admin/active-depot/holdings', [AdminDepotHoldingController::class, 'store'])->name('admin.active-depot.holdings.store');
    Route::post('/admin/active-depot/holdings/refresh-prices', [AdminDepotHoldingController::class, 'refreshPrices'])
        ->middleware('throttle:admin.costly-operation')
        ->name('admin.active-depot.holdings.refresh-prices');
    Route::get('/admin/active-depot/holdings/refresh-prices/{refreshId}', [AdminDepotHoldingController::class, 'refreshPriceStatus'])->name('admin.active-depot.holdings.refresh-prices.status');
    Route::patch('/admin/active-depot/holdings/{holding}/flatex-price', [AdminDepotHoldingController::class, 'updateFlatexPrice'])->name('admin.active-depot.holdings.flatex-price');
    Route::delete('/admin/active-depot/holdings/{holding}', [AdminDepotHoldingController::class, 'destroy'])->name('admin.active-depot.holdings.destroy');
    Route::post('/admin/stocks/search', [AdminStockSearchController::class, 'index'])
        ->middleware('throttle:admin.costly-operation')
        ->name('admin.stocks.search');
    Route::patch('/admin/profile/name', [AdminProfileController::class, 'updateName'])->name('admin.profile.name');
    Route::patch('/admin/profile/password', [AdminProfileController::class, 'updatePassword'])
        ->middleware('throttle:admin.profile.password')
        ->name('admin.profile.password');
    Route::post('/admin/logout', [AdminAuthController::class, 'logout'])->name('admin.logout');

    Route::middleware('role:super_admin')->group(function (): void {
        Route::get('/admin/cloudways/status', [AdminCloudwaysController::class, 'status'])->name('admin.cloudways.status');
        Route::get('/admin/cloudways/operation', [AdminCloudwaysOperationController::class, 'show'])->name('admin.cloudways.operation.show');
        Route::post('/admin/cloudways/operation', [AdminCloudwaysOperationController::class, 'store'])->name('admin.cloudways.operation.store');
        Route::post('/admin/cloudways/check', [AdminCloudwaysController::class, 'show'])
            ->middleware('throttle:admin.costly-operation')
            ->name('admin.cloudways.show');
        Route::post('/admin/cloudways/sync', [AdminCloudwaysController::class, 'sync'])
            ->middleware('throttle:admin.costly-operation')
            ->name('admin.cloudways.sync');
        Route::get('/admin/users', [AdminUserController::class, 'index'])->name('admin.users.index');
        Route::post('/admin/users', [AdminUserController::class, 'store'])->name('admin.users.store');
        Route::patch('/admin/users/{user}', [AdminUserController::class, 'update'])->name('admin.users.update');
        Route::delete('/admin/users/{user}', [AdminUserController::class, 'destroy'])->name('admin.users.destroy');
        Route::get('/admin/roles', [AdminRoleController::class, 'index'])->name('admin.roles.index');
        Route::post('/admin/roles', [AdminRoleController::class, 'store'])->name('admin.roles.store');
        Route::patch('/admin/roles/{role}', [AdminRoleController::class, 'update'])->name('admin.roles.update');
        Route::delete('/admin/roles/{role}', [AdminRoleController::class, 'destroy'])->name('admin.roles.destroy');
    });
});
