<?php

// Вторая часть install.php. Подключается только после проверки версии PHP и расширений.
use App\Kernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\HttpClient;

defined('ROOT') || exit;
require ROOT.'/vendor/autoload.php';

const LOCAL_HOSTS = ['127.0.0.1', 'localhost', '::1'];

final class StepFailed extends RuntimeException
{
}

function connect(array $db): PDO
{
    try {
        return new PDO(sprintf('pgsql:host=%s;port=%d;dbname=%s;connect_timeout=5', $db['host'], $db['port'], addcslashes($db['name'], "\\' ;")), $db['user'], $db['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    } catch (PDOException $e) {
        sleep(1); // подбор пароля через эту форму должен быть медленным
        $m = $e->getMessage();
        $hint = match (true) {
            str_contains($m, 'Ident authentication') || str_contains($m, 'Peer authentication') => 'PostgreSQL не принимает вход по паролю. В pg_hba.conf замените ident на scram-sha-256 в строках host для 127.0.0.1/32 и ::1/128, затем выполните systemctl reload postgresql.',
            str_contains($m, 'password authentication failed') => 'Неверный пользователь или пароль базы.',
            str_contains($m, 'does not exist') => 'Базы с таким именем нет. Проверьте имя в разделе «Базы данных».',
            str_contains($m, 'no pg_hba.conf entry') => 'В pg_hba.conf нет строки host для этой базы и адреса 127.0.0.1.',
            str_contains($m, 'refused') => 'PostgreSQL не отвечает на этом порту. Проверьте, что он запущен, и номер порта.',
            default => 'Не удалось подключиться к базе: '.$m,
        };
        throw new StepFailed($hint);
    }
}

/** Команда приложения внутри этого же процесса: та же версия PHP, те же расширения. */
function console(Kernel $kernel, array $command): string
{
    $app = new Application($kernel);
    $app->setAutoExit(false);
    $app->setCatchExceptions(false);
    $input = new ArrayInput($command + ['--no-ansi' => true]);
    $input->setInteractive(false);
    $out = new BufferedOutput();
    if (0 !== $app->run($input, $out)) {
        throw new StepFailed('Команда '.$command['command'].' завершилась с ошибкой: '.trim($out->fetch()));
    }

    return $out->fetch();
}

function remove_dir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($dir);
}

/** Nginx работает от другого пользователя: закрываем от него все, кроме public и assets. */
function protect_files(): void
{
    is_dir(ROOT.'/var') || mkdir(ROOT.'/var', 0700);
    foreach (['bin', 'config', 'deploy', 'docker', 'migrations', 'src', 'templates', 'tests', 'var', 'vendor'] as $d) {
        is_dir(ROOT.'/'.$d) && chmod(ROOT.'/'.$d, 0700);
    }
    foreach (glob(ROOT.'/{,.}*', GLOB_BRACE) as $f) {
        if (is_file($f) && !in_array(basename($f), ['index.php', 'install.php'], true)) {
            chmod($f, 0600);
        }
    }
    // Стили должны лежать по адресу /assets, а корень сайта здесь это корень проекта
    is_dir(ROOT.'/assets') || mkdir(ROOT.'/assets', 0755);
    foreach (glob(ROOT.'/public/assets/*') as $f) {
        copy($f, ROOT.'/assets/'.basename($f));
        chmod(ROOT.'/assets/'.basename($f), 0644);
    }
    // Заглушка панели могла бы открываться вместо сайта
    if (is_file(ROOT.'/index.html')) {
        rename(ROOT.'/index.html', ROOT.'/var/index.html.old');
    }
}

function save_env(array $env): void
{
    $tmp = ROOT.'/var/env.'.bin2hex(random_bytes(6)).'.php';
    $old = umask(0077);
    $ok = file_put_contents($tmp, "<?php\n\n// Создано install.php. Файл выполняется, а не показывается, поэтому по ссылке его не прочитать.\nreturn ".var_export($env, true).";\n") && rename($tmp, ENV_FILE);
    umask($old);
    if (!$ok) {
        throw new StepFailed('Не удалось записать '.basename(ENV_FILE).'.');
    }
    function_exists('opcache_invalidate') && opcache_invalidate(ENV_FILE, true);
}

function deploy(bool $demo): array
{
    set_time_limit(300);
    remove_dir(ROOT.'/var/cache/prod');
    function_exists('opcache_reset') && @opcache_reset();
    (new Dotenv())->bootEnv(ROOT.'/.env', overrideExistingVars: true);
    $kernel = new Kernel('prod', false);
    $kernel->boot();
    console($kernel, ['command' => 'doctrine:migrations:migrate']);
    if ($demo) {
        console($kernel, ['command' => 'app:demo:seed']);
    }

    return ['Настройки сохранены', 'Таблицы базы созданы или обновлены', $demo ? 'Демо-данные загружены' : 'Демо-данные не загружались', 'Служебные файлы закрыты от посторонних'];
}

$host = strtolower($_SERVER['HTTP_HOST'] ?? '');
$https = ($_SERVER['HTTPS'] ?? '') && 'off' !== $_SERVER['HTTPS'];
if (!preg_match('/^[a-z0-9.-]+(:\d+)?$/', $host)) {
    http_response_code(400);
    exit('Неверный адрес сайта');
}
$base = ($https ? 'https' : 'http').'://'.$host;
$env = is_file(ENV_FILE) ? include ENV_FILE : null;
$installed = is_array($env);

// Может ли сервер открыть собственный домен: от этого зависит webhook во встроенную имитацию
if ($installed && isset($_GET['self'])) {
    header('Content-Type: text/plain');
    try {
        exit((string) HttpClient::create(['timeout' => 5, 'max_duration' => 8, 'max_redirects' => 0])->request('GET', $env['WEBHOOK_URL'])->getStatusCode());
    } catch (Throwable) {
        exit('0');
    }
}

$error = null;
$steps = null;
$form = ['name' => '', 'user' => '', 'port' => '5432', 'host' => '127.0.0.1'];
if ('POST' === $_SERVER['REQUEST_METHOD']) {
    try {
        $pass = (string) ($_POST['pass'] ?? '');
        if ($installed) {
            if (!hash_equals(rawurldecode((string) parse_url($env['DATABASE_URL'], PHP_URL_PASS)), $pass)) {
                sleep(1);
                throw new StepFailed('Пароль базы не подошел.');
            }
            protect_files();
            $steps = deploy(false);
        } else {
            foreach ($form as $k => $_) {
                $form[$k] = trim((string) ($_POST[$k] ?? $form[$k]));
            }
            // Пока сайт не настроен, форма доступна всем. Чужую базу подставить нельзя: только локальный сервер
            if (!in_array($form['host'], LOCAL_HOSTS, true)) {
                throw new StepFailed('Адрес базы должен быть локальным: 127.0.0.1 или localhost.');
            }
            if ('' === $form['name'] || '' === $form['user'] || '' === $pass) {
                throw new StepFailed('Заполните имя базы, пользователя и пароль.');
            }
            $port = filter_var($form['port'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]) ?: throw new StepFailed('Проверьте номер порта.');
            $pdo = connect(['port' => $port, 'pass' => $pass] + $form);
            $version = explode(' ', $pdo->query('SHOW server_version')->fetchColumn())[0];
            if (version_compare($version, '13', '<')) {
                throw new StepFailed("Нужен PostgreSQL 13 или новее, сейчас $version.");
            }
            if (!$pdo->query("SELECT COALESCE(has_schema_privilege(current_schema(), 'CREATE'), false)::int")->fetchColumn()) {
                throw new StepFailed('У пользователя базы нет права создавать таблицы. Выполните от root: sudo -u postgres psql -d '.escapeshellarg($form['name'])." -c 'GRANT ALL ON SCHEMA public TO \"".str_replace('"', '""', $form['user'])."\"'");
            }
            $pdo = null;
            protect_files();
            $env = [
                'APP_ENV' => 'prod',
                'APP_DEBUG' => '0',
                'APP_SECRET' => bin2hex(random_bytes(32)),
                'DATABASE_URL' => sprintf('postgresql://%s:%s@%s:%d/%s?serverVersion=%s&charset=utf8', rawurlencode($form['user']), rawurlencode($pass), '::1' === $form['host'] ? '[::1]' : $form['host'], $port, rawurlencode($form['name']), $version),
                'OTP_TEST_CODE' => '0000',
                'WEBHOOK_URL' => $base.'/demo/crm/webhook',
                'TRUSTED_PROXIES' => '127.0.0.1',
                'WEB_WORKER' => '1',
                'CRON_TOKEN' => bin2hex(random_bytes(20)),
            ];
            save_env($env);
            try {
                $steps = deploy(!empty($_POST['demo']));
            } catch (Throwable $e) {
                @unlink(ENV_FILE); // можно исправить и отправить форму снова
                function_exists('opcache_invalidate') && opcache_invalidate(ENV_FILE, true);
                throw $e;
            }
        }
    } catch (StepFailed $e) {
        $error = $e->getMessage();
    } catch (Throwable $e) {
        $error = 'Установка прервана: '.$e->getMessage();
    }
}

if ($steps) {
    $cron = 'curl -fsS -m 55 '.preg_replace('#/demo/crm/webhook$#', '', $env['WEBHOOK_URL']).'/worker/'.$env['CRON_TOKEN'].' >/dev/null';
    $list = implode('', array_map(static fn ($s) => '<li><span class="t">Готово</span> '.h($s).'</li>', $steps));
    page('Готово', '<h1>Установка завершена</h1>
<div class="box"><h2>Сделано</h2><ul>'.$list.'</ul></div>
<div class="box"><h2>Проверка сайта</h2><ul id="live"><li class="mute">Проверяю…</li></ul></div>
<div class="box"><h2>Последний шаг: планировщик</h2><p>Webhook уходят сразу после записи. Чтобы повторять неудачные отправки, создайте в панели задание планировщика (CRON) от пользователя сайта, каждую минуту:</p><pre>'.h($cron).'</pre><p class="mute">Ссылка секретная, не публикуйте ее.</p></div>
<a class="btn" href="'.h($base).'/">Открыть сайт</a>
<script>
const live=document.getElementById("live"),rows=[];
const put=(ok,t,fix)=>{const li=document.createElement("li"),b=document.createElement("span");b.className="t"+(ok?"":" bad");b.textContent=ok?"Готово":"Нужно";li.append(b," "+t);if(!ok){const f=document.createElement("span");f.className="fix";f.textContent=fix;li.append(f)}live.append(li)};
const get=async u=>{try{const r=await fetch(u,{cache:"no-store",redirect:"follow"});return{s:r.status,t:await r.text()}}catch(e){return{s:0,t:""}}};
(async()=>{live.replaceChildren();
let r=await get("/login");put(r.s===200&&r.t.includes("Вход по телефону"),"Страницы открываются","Ответ "+r.s+". В настройках сайта в панели включите обработку ЧПУ (человекопонятных URL) для режима FastCGI (Nginx + PHP-FPM) и обновите эту страницу. Другой способ: правила Nginx из deploy/README.md.");
r=await get("/assets/app.css");put(r.s===200&&r.t.includes("--accent"),"Стили подключены","Ответ "+r.s+" для /assets/app.css. Проверьте, что папка assets есть в корне сайта.");
const open=[];for(const [u,mark] of [["/.env","APP_SECRET"],["/.env.local.php","DATABASE_URL"],["/composer.json","\"require\""],["/composer.lock","content-hash"],["/config/services.yaml","_defaults"],["/README.md","#"]]){r=await get(u);if(r.s===200&&r.t.includes(mark)&&!/<!DOCTYPE/i.test(r.t))open.push(u)}
put(!open.length,"Служебные файлы закрыты","Снаружи открываются: "+open.join(", ")+". Подключите правила Nginx из deploy/README.md.");
r=await get("/install.php?self=1");put(+r.t>0,"Сервер видит собственный домен","Сервер не может открыть свой адрес (NAT, DNS или сертификат). Сайт работает, но события не дойдут до встроенной имитации внешней системы.");
})();
</script>');
}

$err = $error ? '<div class="box err" role="alert">'.nl2br(h($error)).'</div>' : '';
$busy = '<script>document.querySelector("form").onsubmit=e=>{const b=e.target.querySelector("button");b.disabled=true;b.textContent="Выполняю, до минуты…"}</script>';
if ($installed) {
    page('Обновление', '<h1>Сервис установлен</h1><p class="mute">После загрузки новой версии файлов обновите базу и кеш. Записи и настройки сохранятся.</p>'.$err.'<form method="post" class="box"><label for="pass">Пароль базы, указанный при установке</label><input type="password" id="pass" name="pass" required autocomplete="off"><button>Обновить</button></form><p><a href="/">Открыть сайт</a></p>'.$busy);
}
$warn = $https ? '' : '<div class="box err">Сайт открыт без HTTPS. Сначала выпустите сертификат Let’s Encrypt в панели и откройте эту страницу по https://.</div>';
page('Установка', '<h1>Установка сервиса записи</h1><p class="mute">Создайте в панели базу PostgreSQL и укажите ее данные. Остальное настроится само.</p>'.$warn.$err.'
<form method="post" class="box"><h2>База данных</h2>
<label for="name">Имя базы</label><input type="text" id="name" name="name" required autocomplete="off" value="'.h($form['name']).'">
<label for="user">Пользователь базы</label><input type="text" id="user" name="user" required autocomplete="off" value="'.h($form['user']).'">
<label for="pass">Пароль</label><input type="password" id="pass" name="pass" required autocomplete="off">
<label for="port">Порт</label><input type="number" id="port" name="port" min="1" max="65535" required value="'.h($form['port']).'">
<label class="ck"><input type="checkbox" name="demo" value="1"'.('POST' === $_SERVER['REQUEST_METHOD'] && empty($_POST['demo']) ? '' : ' checked').'><span>Загрузить демо-данные: два календаря и несколько записей</span></label>
<button>Установить</button></form>
<details class="box"><summary>Проверка сервера: все готово</summary>'.checks_html($checks).'</details>'.$busy);
