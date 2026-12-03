<?php

namespace App\Providers;

use App\Services\FirstRun;
use Native\Desktop\Facades\Window;
use Native\Desktop\Contracts\ProvidesPhpIni;

class NativeAppServiceProvider implements ProvidesPhpIni
{
    /**
     * Executed once the native application has been booted.
     * Use this method to open windows, register global shortcuts, etc.
     */
    public function boot(): void
    {
        // A brand new machine has no schema, no catalog and no user: make them before the window
        // opens, and keep the admin password for the login screen to show once.
        app(FirstRun::class)->setup();

        Window::open()
            ->title('الصيدلية')
            ->width(1360)
            ->height(840)
            ->minWidth(900)
            ->minHeight(600);
    }

    /**
     * Return an array of php.ini directives to be set.
     */
    public function phpIni(): array
    {
        return [
        ];
    }
}
