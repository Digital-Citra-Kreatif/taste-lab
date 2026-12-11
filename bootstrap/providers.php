<?php

use App\Providers\AdminPanelProvider;
use App\Providers\AppServiceProvider;
use TasteLab\Ai\TasteAiServiceProvider;

return [
    AdminPanelProvider::class,
    AppServiceProvider::class,
    TasteAiServiceProvider::class,
];
