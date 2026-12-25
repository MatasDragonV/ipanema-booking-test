<?php

// Для локального запуска без Nginx: php -S 127.0.0.1:8000 -t public bin/router.php
$public = dirname(__DIR__).'/public';
$path = parse_url($_SERVER['REQUEST_URI'], \PHP_URL_PATH);
if ('/' !== $path && is_file($public.$path) && !str_ends_with($path, '.php')) {
    return false;
}
$_SERVER['SCRIPT_FILENAME'] = $public.'/index.php';
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/index.php';
require $public.'/index.php';
