<?php

// Точка входа, когда корень сайта это корень проекта (стандартная папка ISPmanager).
// В остальных случаях работает public/index.php.
use App\Kernel;

require_once __DIR__.'/vendor/autoload_runtime.php';

return static fn (array $context) => new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']);
