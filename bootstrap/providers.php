<?php

use App\Providers\AdminPanelProvider;
use App\Providers\AppServiceProvider;
use TasteLab\Ai\TasteAiServiceProvider;
use TasteLab\Curation\TasteCurationServiceProvider;

return [
    AdminPanelProvider::class,
    AppServiceProvider::class,
    TasteAiServiceProvider::class,
    TasteCurationServiceProvider::class,
];
