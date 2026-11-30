<?php

use App\Providers\AppServiceProvider;
use App\Providers\AttendancePrintingServiceProvider;
use App\Providers\ReportingServiceProvider;
use App\Providers\SelfServiceServiceProvider;

return [
    AppServiceProvider::class,
    SelfServiceServiceProvider::class,
    ReportingServiceProvider::class,
    AttendancePrintingServiceProvider::class,
];
