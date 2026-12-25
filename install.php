<?php
/**
 * Установка и обновление через браузер: https://ДОМЕН/install.php
 * Работает на той версии PHP, которая выбрана для сайта. Консоль не нужна.
 *
 * Начало файла намеренно написано на старом синтаксисе: на PHP 7 страница должна открыться и сказать, что не так.
 */
error_reporting(E_ALL);
ini_set('display_errors', '0');
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
header("Content-Security-Policy: default-src 'self'; style-src 'unsafe-inline'; script-src 'unsafe-inline'; frame-ancestors 'none'");

define('ROOT', __DIR__);
define('ENV_FILE', ROOT . '/.env.local.php');

function h($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

function site_user()
{
    if (function_exists('posix_geteuid')) {
        $u = posix_getpwuid(posix_geteuid());
        if ($u) { return $u['name']; }
    }
    return preg_match('#^/var/www/([^/]+)/data/#', ROOT, $m) ? $m[1] : 'ПОЛЬЗОВАТЕЛЬ';
}

/** Список проверок: [название, прошла ли, что сделать] */
function requirements()
{
    $v = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
    $list = array(array('PHP ' . PHP_VERSION . ' (нужна 8.2 или новее)', PHP_VERSION_ID >= 80200, 'В настройках сайта в панели выберите PHP 8.4. Если ее нет в списке, установите: «Настройки», «Конфигурация ПО».'));
    foreach (array('pdo_pgsql', 'intl', 'mbstring', 'ctype', 'iconv') as $e) {
        $file = is_file(ini_get('extension_dir') . '/' . $e . '.so');
        $list[] = array('Расширение ' . $e, extension_loaded($e), ($file ? 'Установлено, но выключено.' : 'Не установлено.')
            . ' В панели: «PHP», версия ' . $v . ', «Расширения», включить ' . $e . ($e === 'pdo_pgsql' ? ' (вместе с pgsql и pdo)' : '') . '.');
    }
    $list[] = array('Зависимости (папка vendor)', is_file(ROOT . '/vendor/autoload_runtime.php'), 'Возьмите архив booking-server.zip: в нем зависимости уже есть. Для исходников выполните composer install --no-dev.');

    // Файлы, распакованные от root, PHP изменить не сможет
    $foreign = array();
    $dirs = array('.', 'bin', 'config', 'deploy', 'docker', 'migrations', 'public', 'src', 'templates', 'tests', 'var', 'vendor');
    $probe = ROOT . '/.install-' . md5(uniqid('', true));
    $me = @touch($probe) ? fileowner($probe) : null;
    @unlink($probe);
    foreach ($dirs as $d) {
        if (is_dir(ROOT . '/' . $d) && ($me === null || fileowner(ROOT . '/' . $d) !== $me)) { $foreign[] = $d; }
    }
    foreach (array('.env', 'composer.json', 'composer.lock') as $f) {
        if (is_file(ROOT . '/' . $f) && ($me === null || fileowner(ROOT . '/' . $f) !== $me)) { $foreign[] = $f; }
    }
    $u = site_user();
    $list[] = array('Файлы принадлежат пользователю сайта', !$foreign, 'Архив распакован от другого пользователя. Выполните от root: chown -R ' . $u . ':' . $u . ' ' . ROOT);
    return $list;
}

function page($title, $body)
{
    echo '<!DOCTYPE html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . h($title) . '</title><style>
*{box-sizing:border-box}body{margin:0;background:#f6f8f8;color:#17252b;font:16px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}main{max-width:44rem;margin:0 auto;padding:1.5rem 1rem 4rem}
h1{font-size:1.6rem;margin:0 0 .3rem}h2{font-size:1.1rem;margin:0 0 .7rem}.box{background:#fff;border:1px solid #dfe5e6;border-radius:.75rem;padding:1.1rem;margin:1rem 0}.mute{color:#5d6d74}
ul{list-style:none;padding:0;margin:0}li{padding:.45rem 0;border-top:1px solid #edf0f1}li:first-child{border:0}.t{display:inline-block;min-width:4.2rem;font-weight:600;color:#0b6e63}.t.bad{color:#9b2c20}.t.wait{color:#5d6d74}.fix{display:block;margin-top:.2rem;color:#5d6d74;overflow-wrap:anywhere}
label{display:block;margin:.8rem 0 .25rem}input[type=text],input[type=password],input[type=number]{width:100%;min-height:2.75rem;padding:.5rem .75rem;font:inherit;border:1px solid #c6d0d2;border-radius:.5rem}.ck{display:flex;gap:.6rem;align-items:flex-start}.ck input{margin-top:.35rem}
button,.btn{display:inline-block;min-height:2.75rem;padding:.6rem 1.1rem;font:inherit;border:0;border-radius:.55rem;background:#0b6e63;color:#fff;text-decoration:none;cursor:pointer;margin-top:1rem}button:disabled{opacity:.6}:focus-visible{outline:3px solid rgba(11,110,99,.45);outline-offset:2px}
.err{background:#fbe9e7;border-color:#e9b8b1}.ok{background:#e8f3f1;border-color:#b9d8d2}pre{white-space:pre-wrap;overflow-wrap:anywhere;background:#f1f4f4;border-radius:.5rem;padding:.7rem;font-size:.88rem;margin:.6rem 0 0}a{color:#0b6e63}</style></head><body><main>' . $body . '</main></body></html>';
    exit;
}

function checks_html($list)
{
    $s = '<ul>';
    foreach ($list as $c) {
        $s .= '<li><span class="t' . ($c[1] ? '' : ' bad') . '">' . ($c[1] ? 'Готово' : 'Нужно') . '</span> ' . h($c[0]) . ($c[1] ? '' : '<span class="fix">' . h($c[2]) . '</span>') . '</li>';
    }
    return $s . '</ul>';
}

$checks = requirements();
$ready = true;
foreach ($checks as $c) { $ready = $ready && $c[1]; }

if (!$ready) {
    page('Установка', '<h1>Почти готово к установке</h1><p class="mute">Исправьте отмеченное и обновите страницу. На сервере пока ничего не изменено.</p><div class="box">' . checks_html($checks) . '</div><a class="btn" href="install.php">Проверить снова</a>');
}

require ROOT . '/deploy/web-install.php';
