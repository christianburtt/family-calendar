<?php

use App\Medical\Providers\MedicalServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\FortifyServiceProvider;
use App\Shopping\Providers\ShoppingServiceProvider;

return [
    AppServiceProvider::class,
    FortifyServiceProvider::class,
    MedicalServiceProvider::class,
    ShoppingServiceProvider::class,
];
