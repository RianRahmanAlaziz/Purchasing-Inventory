<?php

namespace App\Providers;

use App\Domain\Maintenance\Models\MaintenanceAsset;
use App\Domain\Maintenance\Models\MaintenanceRequest;
use App\Domain\Maintenance\Models\MaintenanceWorkOrder;
use App\Domain\Maintenance\Policies\MaintenanceRequestPolicy;
use App\Domain\Maintenance\Policies\MaintenanceWorkOrderPolicy;
use App\Domain\Maintenance\Policies\MaintenanceAssetPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::policy(\App\Domain\Maintenance\Models\MaintenanceVehicleLoan::class, \App\Domain\Maintenance\Policies\MaintenanceVehicleLoanPolicy::class);
        Gate::policy(MaintenanceRequest::class, MaintenanceRequestPolicy::class);
        Gate::policy(MaintenanceWorkOrder::class, MaintenanceWorkOrderPolicy::class);

        Gate::policy(
            MaintenanceAsset::class,
            MaintenanceAssetPolicy::class,
        );
    }
}
