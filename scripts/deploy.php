<?php

/**
 * Windows 与 XAMPP 环境下的 WorldCup2026 首次部署程序。
 *
 * @author 谭锦睿 2412771
 * @date 2026-11-30
 */

const DEPLOY_REQUIRED_PERMISSIONS = [
    'managePortal',
    'manageNews',
    'manageFootball',
];

const DEPLOY_REQUIRED_TABLES = [
    'user',
    'auth_assignment',
    'auth_item',
    'auth_item_child',
    'auth_rule',
    'migration',
    'wc_portal_team',
    'wc_portal_member',
    'wc_portal_message',
    'wc_portal_reply',
    'wc_portal_assignment',
    'wc_news_category',
    'wc_news_article',
    'wc_news_tag',
    'wc_news_article_tag',
    'wc_football_team',
    'wc_football_player',
    'wc_football_stadium',
    'wc_football_match',
    'wc_football_match_goal',
];

class DeploymentException extends RuntimeException
{
}

$temporaryCredentialFile = null;
$deploymentExitCode = 1;

try {
    $deploymentExitCode = main($argv);
} catch (DeploymentException $exception) {
    fwrite(STDERR, PHP_EOL . '[失败] ' . $exception->getMessage() . PHP_EOL);
} catch (Throwable $exception) {
    fwrite(STDERR, PHP_EOL . '[失败] 部署程序发生未预期错误（' . get_class($exception) . '）。' . PHP_EOL);
} finally {
    if (is_string($temporaryCredentialFile) && is_file($temporaryCredentialFile)) {
        $size = filesize($temporaryCredentialFile);
        if (is_int($size) && $size > 0) {
            @file_put_contents($temporaryCredentialFile, str_repeat("\0", $size), LOCK_EX);
        }
        @unlink($temporaryCredentialFile);
    }
}

exit($deploymentExitCode);

/**
 * @param array $arguments
 * @return int
 */
function main(array $arguments)
{
    global $temporaryCredentialFile;

    $root = dirname(__DIR__);
    $options = parseOptions($arguments);

    if (isset($options['help'])) {
        printUsage();
        return 0;
    }

    printHeader();
    assertEnvironment($root);

    $xamppPath = isset($options['xampp'])
        ? normalizeUserPath($options['xampp'], '--xampp')
        : inferXamppPath($root);

    $composer = resolveComposer(isset($options['composer']) ? $options['composer'] : null);
    $mysql = resolveMysqlClient(
        isset($options['mysql']) ? $options['mysql'] : null,
        $xamppPath,
        $root
    );

    if (isset($options['check'])) {
        printStaticCheck($root, $composer, $mysql);
        return $composer !== null && $mysql !== null ? 0 : 1;
    }

    assertFreshProject($root);

    if ($composer === null) {
        $composer = resolveComposer(promptValue('Composer 可执行文件或 composer.phar 路径'));
    }
    if ($composer === null) {
        throw new DeploymentException('未找到 Composer。请使用 --composer 指定实际路径。');
    }

    if ($mysql === null) {
        $mysql = resolveMysqlClient(
            promptValue('mysql.exe 或 mariadb.exe 路径'),
            $xamppPath,
            $root
        );
    }
    if ($mysql === null) {
        throw new DeploymentException('未找到 MariaDB/MySQL 客户端。请使用 --mysql 指定实际路径。');
    }

    say('PHP：' . PHP_BINARY);
    say('Composer：' . $composer);
    say('数据库客户端：' . $mysql);

    $database = collectDatabaseSettings($options);
    $site = collectSiteSettings($root, $options);

    $temporaryCredentialFile = createMysqlClientConfig($database);

    say('检查数据库服务和目标数据库状态……');
    $databaseExists = (int) mysqlScalar(
        $mysql,
        $temporaryCredentialFile,
        "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = '"
        . $database['name']
        . "'"
    ) === 1;

    if ($databaseExists) {
        $tableCount = (int) mysqlScalar(
            $mysql,
            $temporaryCredentialFile,
            "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '"
            . $database['name']
            . "'"
        );
        if ($tableCount !== 0) {
            throw new DeploymentException(
                '目标数据库不是空库（检测到 ' . $tableCount
                . ' 张表）。部署程序不会删除或覆盖现有数据。'
            );
        }
    }

    say('安装 composer.lock 中锁定的生产依赖……');
    runRequiredCommand(
        array_merge(
            composerCommand($composer),
            ['install', '--no-dev', '--prefer-dist', '--no-interaction']
        ),
        $root
    );
    assertFilesExist($root, [
        'vendor/autoload.php',
        'vendor/yiisoft/yii2/Yii.php',
    ], 'Composer 安装完成后仍缺少必要依赖');

    say('检查生产依赖的平台要求……');
    runRequiredCommand(
        array_merge(composerCommand($composer), ['check-platform-reqs', '--no-dev']),
        $root
    );

    say('执行 Yii2 Production 初始化……');
    runRequiredCommand(
        [PHP_BINARY, $root . DIRECTORY_SEPARATOR . 'init', '--env=Production', '--overwrite=n'],
        $root
    );
    assertInitializationResult($root);

    say('生成数据库、访问路径及 Cookie 隔离配置……');
    writeLocalConfiguration($root, $database, $site);

    if (!$databaseExists) {
        say('创建目标空数据库……');
        mysqlExecute(
            $mysql,
            $temporaryCredentialFile,
            'CREATE DATABASE `' . $database['name']
            . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
        );
    }

    say('导入 data/install.sql……');
    $importResult = runProcess(
        [
            $mysql,
            '--defaults-extra-file=' . $temporaryCredentialFile,
            '--default-character-set=utf8mb4',
            $database['name'],
        ],
        $root,
        false,
        $root . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'install.sql'
    );
    if ($importResult['code'] !== 0) {
        throw new DeploymentException(
            '数据库导入失败。新数据库可能包含部分已提交的 DDL，请不要在其上直接重试。'
        );
    }

    removeCredentialFile($temporaryCredentialFile);
    $temporaryCredentialFile = null;

    say('交互创建初始管理员……');
    runRequiredCommand(
        [PHP_BINARY, $root . DIRECTORY_SEPARATOR . 'yii', 'install/admin'],
        $root
    );

    say('执行部署结果检查……');
    $verification = verifyDeployment($root, $database);
    foreach ($verification['messages'] as $message) {
        say($message);
    }

    foreach (DEPLOY_REQUIRED_PERMISSIONS as $permissionName) {
        runRequiredCommand(
            [
                PHP_BINARY,
                $root . DIRECTORY_SEPARATOR . 'yii',
                'rbac/check',
                (string) $verification['adminUserId'],
                $permissionName,
            ],
            $root
        );
    }

    $frontendUrl = rtrim($site['origin'], '/') . $site['frontendBaseUrl'];
    $backendUrl = rtrim($site['origin'], '/') . $site['backendBaseUrl'];

    echo PHP_EOL;
    echo '============================================================' . PHP_EOL;
    echo '部署成功。' . PHP_EOL;
    echo '前台：' . $frontendUrl . PHP_EOL;
    echo '后台：' . $backendUrl . PHP_EOL;
    echo '请使用刚创建的管理员账号分别登录前台和后台。' . PHP_EOL;
    echo '============================================================' . PHP_EOL;

    return 0;
}

/**
 * @param array $arguments
 * @return array
 */
function parseOptions(array $arguments)
{
    $options = [];
    $valueOptions = [
        'php',
        'composer',
        'mysql',
        'xampp',
        'db-host',
        'db-port',
        'db-name',
        'db-user',
        'base-path',
        'base-url',
    ];
    $flagOptions = ['help', 'check', 'no-pause'];

    foreach (array_slice($arguments, 1) as $argument) {
        if (substr($argument, 0, 2) !== '--') {
            throw new DeploymentException('无法识别参数：' . $argument);
        }

        $parts = explode('=', substr($argument, 2), 2);
        $name = $parts[0];
        if (in_array($name, $flagOptions, true)) {
            if (count($parts) !== 1) {
                throw new DeploymentException('--' . $name . ' 不接受参数值。');
            }
            $options[$name] = true;
            continue;
        }

        if (!in_array($name, $valueOptions, true) || count($parts) !== 2 || $parts[1] === '') {
            throw new DeploymentException('参数格式无效：' . $argument);
        }
        $options[$name] = $parts[1];
    }

    return $options;
}

function printUsage()
{
    echo <<<'TEXT'
WorldCup2026 Windows 部署程序

用法：
  deploy.bat
  deploy.bat --check
  deploy.bat "--php=C:\xampp\php\php.exe" "--composer=C:\tools\composer\composer.phar"
             "--mysql=C:\xampp\mysql\bin\mysql.exe"

可选参数：
  --php=PATH       deploy.bat 使用的 PHP 路径
  --composer=PATH  Composer 可执行文件或 composer.phar
  --mysql=PATH     mysql.exe 或 mariadb.exe
  --xampp=DIR      XAMPP 安装目录，用于查找 PHP 和数据库客户端
  --db-host=HOST   数据库主机
  --db-port=PORT   数据库端口
  --db-name=NAME   目标数据库名
  --db-user=USER   数据库用户名
  --base-path=PATH 项目 HTTP 路径，例如 /worldcup2026
  --base-url=URL   访问源，例如 http://127.0.0.1
  --check          只执行非破坏性的环境和资源检查
  --no-pause       deploy.bat 结束时不暂停
  --help           显示本帮助

数据库密码和管理员密码始终交互隐藏输入，不支持命令行参数。
TEXT;
    echo PHP_EOL;
}

function printHeader()
{
    echo '============================================================' . PHP_EOL;
    echo ' WorldCup2026 Windows + XAMPP 首次部署' . PHP_EOL;
    echo '============================================================' . PHP_EOL;
}

/**
 * @param string $root
 */
function assertEnvironment($root)
{
    if (PHP_VERSION_ID < 80000 || PHP_VERSION_ID >= 80100) {
        throw new DeploymentException(
            '需要 PHP 8.0.x，当前版本为 ' . PHP_VERSION . '。'
        );
    }

    foreach (['openssl', 'pdo', 'pdo_mysql', 'mbstring'] as $extension) {
        if (!extension_loaded($extension)) {
            throw new DeploymentException('缺少 PHP 扩展：' . $extension);
        }
    }

    assertFilesExist($root, [
        'composer.json',
        'composer.lock',
        'init',
        'environments/index.php',
        'environments/prod/common/config/main-local.php',
        'environments/prod/frontend/config/main-local.php',
        'environments/prod/backend/config/main-local.php',
        'data/install.sql',
        'common/config/.gitignore',
        'frontend/config/.gitignore',
        'backend/config/.gitignore',
    ], '项目部署资源不完整');

    $installSql = file_get_contents($root . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'install.sql');
    if ($installSql === false) {
        throw new DeploymentException('data/install.sql 内容不完整或无法读取。');
    }
    foreach ([
        'user',
        'auth_assignment',
        'auth_item',
        'migration',
        'wc_portal_team',
        'wc_news_article',
        'wc_football_match',
    ] as $tableName) {
        if (strpos($installSql, 'CREATE TABLE `' . $tableName . '`') === false) {
            throw new DeploymentException('data/install.sql 缺少必要数据表：' . $tableName);
        }
    }
    foreach (DEPLOY_REQUIRED_PERMISSIONS as $permissionName) {
        if (strpos($installSql, "'" . $permissionName . "'") === false) {
            throw new DeploymentException('data/install.sql 缺少 RBAC 权限：' . $permissionName);
        }
    }
    if (preg_match('/^\s*DROP\s+(?:DATABASE|TABLE)\b/im', $installSql)) {
        throw new DeploymentException('data/install.sql 含有禁止执行的删除语句。');
    }
    if (preg_match('/^\s*(?:CREATE\s+DATABASE|USE\s+)/im', $installSql)) {
        throw new DeploymentException('data/install.sql 含有固定数据库选择语句。');
    }
    if (preg_match('/^INSERT INTO `(?:user|auth_assignment)`/im', $installSql)) {
        throw new DeploymentException('data/install.sql 不应包含用户账号或用户角色分配数据。');
    }
}

/**
 * @param string $root
 */
function assertFreshProject($root)
{
    $deploymentArtifacts = [
        'common/config/main-local.php',
        'common/config/params-local.php',
        'console/config/main-local.php',
        'console/config/params-local.php',
        'frontend/config/main-local.php',
        'frontend/config/params-local.php',
        'backend/config/main-local.php',
        'backend/config/params-local.php',
        'frontend/web/index.php',
        'backend/web/index.php',
        'yii',
    ];

    $existing = [];
    foreach ($deploymentArtifacts as $relativePath) {
        if (file_exists($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath))) {
            $existing[] = $relativePath;
        }
    }

    if ($existing !== []) {
        throw new DeploymentException(
            '检测到已经初始化或部分初始化的本地文件：'
            . implode(', ', $existing)
            . '。完整安装只允许在全新项目目录执行，以免覆盖有效配置。'
        );
    }
}

/**
 * @param string $root
 * @param string|null $composer
 * @param string|null $mysql
 */
function printStaticCheck($root, $composer, $mysql)
{
    say('PHP 版本与必要扩展：通过。');
    say('项目部署资源：通过。');
    say('Composer：' . ($composer === null ? '未找到' : $composer));
    say('数据库客户端：' . ($mysql === null ? '未找到' : $mysql));

    $initialized = file_exists($root . DIRECTORY_SEPARATOR . 'common/config/main-local.php')
        || file_exists($root . DIRECTORY_SEPARATOR . 'frontend/web/index.php');
    say(
        '当前目录状态：'
        . ($initialized
            ? '已初始化；完整安装会安全停止'
            : '未发现初始化痕迹，可执行完整安装')
    );
    say('--check 未安装依赖、未写入配置、未连接或修改数据库。');
}

/**
 * @param array $options
 * @return array
 */
function collectDatabaseSettings(array $options)
{
    $host = isset($options['db-host'])
        ? $options['db-host']
        : promptValue('数据库主机', '127.0.0.1');
    if (!preg_match('/^(?:[A-Za-z0-9](?:[A-Za-z0-9.-]{0,252}[A-Za-z0-9])?|\[[0-9A-Fa-f:]+\])$/', $host)) {
        throw new DeploymentException('数据库主机格式无效。');
    }

    $portValue = isset($options['db-port'])
        ? $options['db-port']
        : promptValue('数据库端口', '3306');
    if (!ctype_digit((string) $portValue)) {
        throw new DeploymentException('数据库端口必须是整数。');
    }
    $port = (int) $portValue;
    if ($port < 1 || $port > 65535) {
        throw new DeploymentException('数据库端口必须位于 1 到 65535。');
    }

    $name = isset($options['db-name'])
        ? $options['db-name']
        : promptValue('目标数据库名', 'worldcup2026');
    if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $name)) {
        throw new DeploymentException('数据库名只能包含英文字母、数字和下划线，最长 64 字符。');
    }

    $username = isset($options['db-user'])
        ? $options['db-user']
        : promptValue('数据库用户名');
    if ($username === '' || preg_match('/[\x00-\x1F\x7F]/', $username)) {
        throw new DeploymentException('数据库用户名为空或包含控制字符。');
    }

    $password = readHiddenValue('数据库密码（输入隐藏，可为空）：');
    if ($password === null) {
        throw new DeploymentException('无法安全读取数据库密码。');
    }
    if (preg_match('/[\r\n\x00]/', $password)) {
        throw new DeploymentException('数据库密码不能包含换行或空字节。');
    }

    if ($password === '' && !confirm('数据库密码为空，是否确认继续？', false)) {
        throw new DeploymentException('用户取消了部署。');
    }

    return [
        'host' => $host,
        'port' => $port,
        'name' => $name,
        'username' => $username,
        'password' => $password,
    ];
}

/**
 * @param string $root
 * @param array $options
 * @return array
 */
function collectSiteSettings($root, array $options)
{
    $basePath = isset($options['base-path'])
        ? $options['base-path']
        : promptValue('项目 HTTP 路径', inferHttpBasePath($root));
    $basePath = normalizeHttpBasePath($basePath);

    $origin = isset($options['base-url'])
        ? $options['base-url']
        : promptValue('网站访问源', 'http://127.0.0.1');
    $origin = rtrim($origin, '/');
    $parts = parse_url($origin);
    if (
        !is_array($parts)
        || !isset($parts['scheme'], $parts['host'])
        || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)
        || isset($parts['path']) && $parts['path'] !== ''
        || isset($parts['query'])
        || isset($parts['fragment'])
    ) {
        throw new DeploymentException('网站访问源必须是形如 http://127.0.0.1 的 HTTP(S) 地址。');
    }

    return [
        'basePath' => $basePath,
        'origin' => $origin,
        'frontendBaseUrl' => $basePath . '/frontend/web/index.php',
        'backendBaseUrl' => $basePath . '/backend/web/index.php',
    ];
}

/**
 * @param string $root
 * @param array $database
 * @param array $site
 */
function writeLocalConfiguration($root, array $database, array $site)
{
    $commonMainPath = $root . '/common/config/main-local.php';
    $paramsPath = $root . '/common/config/params-local.php';
    $frontendPath = $root . '/frontend/config/main-local.php';
    $backendPath = $root . '/backend/config/main-local.php';

    $common = requireArrayFile($commonMainPath);
    $params = requireArrayFile($paramsPath);
    $frontend = requireArrayFile($frontendPath);
    $backend = requireArrayFile($backendPath);

    $common['components']['db'] = [
        'class' => 'yii\db\Connection',
        'dsn' => 'mysql:host=' . $database['host']
            . ';port=' . $database['port']
            . ';dbname=' . $database['name'],
        'username' => $database['username'],
        'password' => $database['password'],
        'charset' => 'utf8mb4',
    ];

    $params['frontendBaseUrl'] = $site['frontendBaseUrl'];
    $params['backendBaseUrl'] = $site['backendBaseUrl'];

    $frontendKey = isset($frontend['components']['request']['cookieValidationKey'])
        ? (string) $frontend['components']['request']['cookieValidationKey']
        : '';
    $backendKey = isset($backend['components']['request']['cookieValidationKey'])
        ? (string) $backend['components']['request']['cookieValidationKey']
        : '';
    if (strlen($frontendKey) < 24 || strlen($backendKey) < 24 || hash_equals($frontendKey, $backendKey)) {
        throw new DeploymentException('Production 初始化没有生成两份有效且独立的 Cookie 验证密钥。');
    }

    $cookieSuffix = substr(hash('sha256', strtolower(str_replace('\\', '/', $root))), 0, 12);
    $frontendCookiePath = $site['basePath'] . '/frontend/web';
    $backendCookiePath = $site['basePath'] . '/backend/web';

    $frontend['components']['session'] = [
        'name' => 'wc_' . $cookieSuffix . '_frontend',
        'cookieParams' => [
            'httpOnly' => true,
            'sameSite' => 'Lax',
            'path' => $frontendCookiePath,
        ],
    ];
    $frontend['components']['user']['identityCookie'] = [
        'name' => '_identity_wc_' . $cookieSuffix . '_frontend',
        'httpOnly' => true,
        'sameSite' => 'Lax',
        'path' => $frontendCookiePath,
    ];

    $backend['components']['session'] = [
        'name' => 'wc_' . $cookieSuffix . '_backend',
        'cookieParams' => [
            'httpOnly' => true,
            'sameSite' => 'Lax',
            'path' => $backendCookiePath,
        ],
    ];
    $backend['components']['user']['identityCookie'] = [
        'name' => '_identity_wc_' . $cookieSuffix . '_backend',
        'httpOnly' => true,
        'sameSite' => 'Lax',
        'path' => $backendCookiePath,
    ];

    writePhpArrayFile($commonMainPath, $common);
    writePhpArrayFile($paramsPath, $params);
    writePhpArrayFile($frontendPath, $frontend);
    writePhpArrayFile($backendPath, $backend);

    foreach ([$commonMainPath, $paramsPath, $frontendPath, $backendPath] as $path) {
        runRequiredCommand([PHP_BINARY, '-l', $path], $root);
    }
}

/**
 * @param string $path
 * @return array
 */
function requireArrayFile($path)
{
    if (!is_file($path)) {
        throw new DeploymentException('初始化后缺少本地配置：' . $path);
    }
    $value = require $path;
    if (!is_array($value)) {
        throw new DeploymentException('本地配置没有返回数组：' . $path);
    }
    return $value;
}

/**
 * @param string $path
 * @param array $value
 */
function writePhpArrayFile($path, array $value)
{
    $content = "<?php\n\nreturn " . var_export($value, true) . ";\n";
    if (file_put_contents($path, $content, LOCK_EX) === false) {
        throw new DeploymentException('无法写入本地配置：' . $path);
    }
}

/**
 * @param string $root
 */
function assertInitializationResult($root)
{
    assertFilesExist($root, [
        'common/config/main-local.php',
        'common/config/params-local.php',
        'console/config/main-local.php',
        'console/config/params-local.php',
        'frontend/config/main-local.php',
        'frontend/config/params-local.php',
        'backend/config/main-local.php',
        'backend/config/params-local.php',
        'frontend/web/index.php',
        'backend/web/index.php',
        'yii',
    ], 'Yii Production 初始化结果不完整');

    foreach ([
        'frontend/runtime',
        'frontend/web/assets',
        'backend/runtime',
        'backend/web/assets',
        'console/runtime',
        'data/team',
        'data/personal',
    ] as $relativePath) {
        $path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
        if (!is_dir($path) || !is_writable($path)) {
            throw new DeploymentException('必要运行目录不存在或不可写：' . $relativePath);
        }
    }
}

/**
 * @param string $root
 * @param array $database
 * @return array
 */
function verifyDeployment($root, array $database)
{
    $dsn = 'mysql:host=' . $database['host']
        . ';port=' . $database['port']
        . ';dbname=' . $database['name']
        . ';charset=utf8mb4';
    try {
        $pdo = new PDO(
            $dsn,
            $database['username'],
            $database['password'],
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]
        );
    } catch (PDOException $exception) {
        throw new DeploymentException('导入后无法通过 PDO 连接目标数据库。');
    }

    $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    $missingTables = array_values(array_diff(DEPLOY_REQUIRED_TABLES, $tables));
    if ($missingTables !== []) {
        throw new DeploymentException('数据库缺少必要数据表：' . implode(', ', $missingTables));
    }

    $statement = $pdo->prepare(
        "SELECT u.id
         FROM user u
         INNER JOIN auth_assignment a ON a.user_id = CAST(u.id AS CHAR)
         WHERE a.item_name = 'admin' AND u.status = :status
         ORDER BY u.id ASC"
    );
    $statement->execute(['status' => 10]);
    $adminUserId = $statement->fetchColumn();
    if ($adminUserId === false) {
        throw new DeploymentException('没有找到已激活且已分配 admin 角色的管理员账号。');
    }

    verifyFilesFromDatabase($pdo, $root);

    assertFilesExist($root, [
        'frontend/web/index.php',
        'backend/web/index.php',
        'frontend/web/css/site.css',
        'frontend/web/css/theme.css',
        'frontend/web/images/home/hero-original.jpg',
        'data/.htaccess',
    ], '部署后的前后台入口或关键资源不完整');

    foreach ([
        'frontend/runtime',
        'frontend/web/assets',
        'backend/runtime',
        'backend/web/assets',
        'console/runtime',
        'data/team',
        'data/personal',
    ] as $relativePath) {
        $path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
        if (!is_dir($path) || !is_writable($path)) {
            throw new DeploymentException('运行目录不可写：' . $relativePath);
        }
    }

    return [
        'adminUserId' => (int) $adminUserId,
        'messages' => [
            '数据库连接及 20 张必要表：通过。',
            '管理员账号与 admin 角色：通过。',
            '课程资料、成员图片及关键前端资源：通过。',
            '前后台入口与运行目录：通过。',
        ],
    ];
}

/**
 * @param PDO $pdo
 * @param string $root
 */
function verifyFilesFromDatabase(PDO $pdo, $root)
{
    $assignmentPaths = $pdo->query(
        "SELECT relative_path FROM wc_portal_assignment
         WHERE relative_path IS NOT NULL AND relative_path <> ''"
    )->fetchAll(PDO::FETCH_COLUMN);
    foreach ($assignmentPaths as $relativePath) {
        assertSafeExistingFile($root, $relativePath, $root . DIRECTORY_SEPARATOR . 'data');
    }

    $avatarPaths = $pdo->query(
        "SELECT avatar_path FROM wc_portal_member
         WHERE avatar_path IS NOT NULL AND avatar_path <> ''"
    )->fetchAll(PDO::FETCH_COLUMN);
    foreach ($avatarPaths as $relativePath) {
        assertSafeExistingFile(
            $root . DIRECTORY_SEPARATOR . 'frontend' . DIRECTORY_SEPARATOR . 'web',
            $relativePath,
            $root . DIRECTORY_SEPARATOR . 'frontend' . DIRECTORY_SEPARATOR . 'web'
        );
    }

    $logoPaths = $pdo->query(
        "SELECT logo_path FROM wc_portal_team
         WHERE logo_path IS NOT NULL AND logo_path <> ''"
    )->fetchAll(PDO::FETCH_COLUMN);
    foreach ($logoPaths as $relativePath) {
        assertSafeExistingFile(
            $root . DIRECTORY_SEPARATOR . 'frontend' . DIRECTORY_SEPARATOR . 'web',
            $relativePath,
            $root . DIRECTORY_SEPARATOR . 'frontend' . DIRECTORY_SEPARATOR . 'web'
        );
    }
}

/**
 * @param string $base
 * @param string $relativePath
 * @param string $allowedRoot
 */
function assertSafeExistingFile($base, $relativePath, $allowedRoot)
{
    $relativePath = str_replace('\\', '/', trim((string) $relativePath));
    if (
        $relativePath === ''
        || strpos($relativePath, "\0") !== false
        || preg_match('#^(?:[A-Za-z]:|/|//)#', $relativePath)
        || preg_match('#(?:^|/)\.\.(?:/|$)#', $relativePath)
    ) {
        throw new DeploymentException('数据库包含不安全的资源相对路径。');
    }

    $candidate = $base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
    $realFile = realpath($candidate);
    $realAllowedRoot = realpath($allowedRoot);
    if ($realFile === false || $realAllowedRoot === false || !is_file($realFile)) {
        throw new DeploymentException('数据库引用的资源文件不存在：' . $relativePath);
    }

    $prefix = rtrim(str_replace('\\', '/', $realAllowedRoot), '/') . '/';
    $normalizedFile = str_replace('\\', '/', $realFile);
    if (stripos($normalizedFile, $prefix) !== 0) {
        throw new DeploymentException('数据库引用的资源文件超出允许目录。');
    }
}

/**
 * @param string $mysql
 * @param string $credentialFile
 * @param string $sql
 * @return string
 */
function mysqlScalar($mysql, $credentialFile, $sql)
{
    $result = runProcess(
        [
            $mysql,
            '--defaults-extra-file=' . $credentialFile,
            '--batch',
            '--skip-column-names',
            '--execute=' . $sql,
        ],
        dirname(__DIR__),
        true
    );
    if ($result['code'] !== 0) {
        throw new DeploymentException('无法连接数据库服务或执行只读检查。');
    }
    return trim($result['stdout']);
}

/**
 * @param string $mysql
 * @param string $credentialFile
 * @param string $sql
 */
function mysqlExecute($mysql, $credentialFile, $sql)
{
    $result = runProcess(
        [
            $mysql,
            '--defaults-extra-file=' . $credentialFile,
            '--execute=' . $sql,
        ],
        dirname(__DIR__),
        true
    );
    if ($result['code'] !== 0) {
        throw new DeploymentException('数据库命令执行失败。请检查账号是否具有创建数据库权限。');
    }
}

/**
 * @param array $database
 * @return string
 */
function createMysqlClientConfig(array $database)
{
    $path = tempnam(sys_get_temp_dir(), 'wc2026-');
    if ($path === false) {
        throw new DeploymentException('无法创建临时数据库客户端配置。');
    }

    $configPath = $path . '.cnf';
    if (!@rename($path, $configPath)) {
        @unlink($path);
        throw new DeploymentException('无法准备临时数据库客户端配置。');
    }

    $content = "[client]\r\n"
        . 'host=' . mysqlOptionValue($database['host']) . "\r\n"
        . 'port=' . $database['port'] . "\r\n"
        . 'user=' . mysqlOptionValue($database['username']) . "\r\n"
        . 'password=' . mysqlOptionValue($database['password']) . "\r\n"
        . "protocol=tcp\r\n"
        . "default-character-set=utf8mb4\r\n";
    if (file_put_contents($configPath, $content, LOCK_EX) === false) {
        @unlink($configPath);
        throw new DeploymentException('无法写入临时数据库客户端配置。');
    }
    @chmod($configPath, 0600);
    return $configPath;
}

/**
 * @param string $value
 * @return string
 */
function mysqlOptionValue($value)
{
    if (preg_match('/[\r\n\x00]/', $value)) {
        throw new DeploymentException('数据库连接参数包含非法控制字符。');
    }
    return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
}

/**
 * @param string|null $path
 */
function removeCredentialFile($path)
{
    if (is_string($path) && is_file($path)) {
        $size = filesize($path);
        if (is_int($size) && $size > 0) {
            @file_put_contents($path, str_repeat("\0", $size), LOCK_EX);
        }
        if (!@unlink($path)) {
            throw new DeploymentException('临时数据库凭据文件无法删除，已停止后续流程。');
        }
    }
}

/**
 * @param array $command
 * @param string $cwd
 * @param bool $capture
 * @param string|null $stdinFile
 * @return array
 */
function runProcess(array $command, $cwd, $capture = false, $stdinFile = null)
{
    $command = wrapBatchCommand($command);
    $descriptors = [
        0 => $stdinFile === null
            ? ['file', 'php://stdin', 'r']
            : ['file', $stdinFile, 'r'],
        1 => $capture ? ['pipe', 'w'] : ['file', 'php://stdout', 'w'],
        2 => $capture ? ['pipe', 'w'] : ['file', 'php://stderr', 'w'],
    ];

    $process = proc_open(
        $command,
        $descriptors,
        $pipes,
        $cwd,
        null,
        ['bypass_shell' => true]
    );
    if (!is_resource($process)) {
        throw new DeploymentException('无法启动外部程序。');
    }

    $stdout = '';
    $stderr = '';
    if ($capture) {
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
    }

    $code = proc_close($process);
    return [
        'code' => $code,
        'stdout' => $stdout,
        'stderr' => $stderr,
    ];
}

/**
 * @param array $command
 * @param string $cwd
 */
function runRequiredCommand(array $command, $cwd)
{
    $result = runProcess($command, $cwd, false);
    if ($result['code'] !== 0) {
        throw new DeploymentException('外部命令执行失败，退出状态为 ' . $result['code'] . '。');
    }
}

/**
 * @param array $command
 * @return array
 */
function wrapBatchCommand(array $command)
{
    if (
        DIRECTORY_SEPARATOR === '\\'
        && isset($command[0])
        && preg_match('/\.(?:bat|cmd)$/i', $command[0])
    ) {
        return [
            getenv('COMSPEC') ?: 'cmd.exe',
            '/D',
            '/S',
            '/C',
            implode(' ', array_map('escapeshellarg', $command)),
        ];
    }
    return $command;
}

/**
 * @param string $composer
 * @return array
 */
function composerCommand($composer)
{
    return preg_match('/\.phar$/i', $composer)
        ? [PHP_BINARY, $composer]
        : [$composer];
}

/**
 * @param string|null $requested
 * @return string|null
 */
function resolveComposer($requested)
{
    if ($requested !== null) {
        $path = resolveExistingFile($requested);
        return $path !== null && preg_match('/(?:composer(?:\.phar|\.bat|\.cmd|\.exe)?)$/i', $path)
            ? $path
            : null;
    }

    $projectPhar = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'composer.phar';
    if (is_file($projectPhar)) {
        return realpath($projectPhar);
    }

    return findOnPath(['composer.bat', 'composer.cmd', 'composer.exe', 'composer']);
}

/**
 * @param string|null $requested
 * @param string|null $xamppPath
 * @param string $root
 * @return string|null
 */
function resolveMysqlClient($requested, $xamppPath, $root)
{
    if ($requested !== null) {
        $path = resolveExistingFile($requested);
        return $path !== null && preg_match('/(?:mysql|mariadb)\.exe$/i', $path)
            ? $path
            : null;
    }

    $candidates = [];
    if ($xamppPath !== null) {
        $candidates[] = $xamppPath . '/mysql/bin/mysql.exe';
        $candidates[] = $xamppPath . '/mysql/bin/mariadb.exe';
    }
    $inferred = dirname(dirname($root));
    $candidates[] = $inferred . '/mysql/bin/mysql.exe';
    $candidates[] = $inferred . '/mysql/bin/mariadb.exe';

    foreach ($candidates as $candidate) {
        $resolved = resolveExistingFile($candidate);
        if ($resolved !== null) {
            return $resolved;
        }
    }

    return findOnPath(['mysql.exe', 'mariadb.exe', 'mysql', 'mariadb']);
}

/**
 * @param string $root
 * @return string|null
 */
function inferXamppPath($root)
{
    $candidate = dirname(dirname($root));
    return is_dir($candidate . DIRECTORY_SEPARATOR . 'php')
        && is_dir($candidate . DIRECTORY_SEPARATOR . 'mysql')
        ? realpath($candidate)
        : null;
}

/**
 * @param array $names
 * @return string|null
 */
function findOnPath(array $names)
{
    $directories = explode(PATH_SEPARATOR, (string) getenv('PATH'));
    foreach ($directories as $directory) {
        $directory = trim($directory, " \t\n\r\0\x0B\"");
        if ($directory === '') {
            continue;
        }
        foreach ($names as $name) {
            $candidate = $directory . DIRECTORY_SEPARATOR . $name;
            if (is_file($candidate)) {
                return realpath($candidate);
            }
        }
    }
    return null;
}

/**
 * @param string $path
 * @return string|null
 */
function resolveExistingFile($path)
{
    $path = trim($path, " \t\n\r\0\x0B\"");
    return is_file($path) ? realpath($path) : null;
}

/**
 * @param string $path
 * @param string $label
 * @return string
 */
function normalizeUserPath($path, $label)
{
    $path = trim($path, " \t\n\r\0\x0B\"");
    if ($path === '' || !is_dir($path)) {
        throw new DeploymentException($label . ' 指向的目录不存在。');
    }
    return realpath($path);
}

/**
 * @param string $root
 * @return string
 */
function inferHttpBasePath($root)
{
    $normalized = str_replace('\\', '/', $root);
    if (preg_match('#/htdocs/(.+)$#i', $normalized, $matches)) {
        $relativePath = trim($matches[1], '/');
    } else {
        $relativePath = basename($root);
    }

    $segments = array_filter(explode('/', $relativePath), 'strlen');
    return '/' . implode('/', array_map('rawurlencode', $segments));
}

/**
 * @param string $path
 * @return string
 */
function normalizeHttpBasePath($path)
{
    $path = trim(str_replace('\\', '/', $path));
    if ($path === '' || $path === '/') {
        return '';
    }

    if (
        $path[0] !== '/'
        || preg_match('/%(?![0-9A-Fa-f]{2})/', $path)
        || preg_match('/%(?:2F|5C)/i', $path)
    ) {
        throw new DeploymentException('项目 HTTP 路径必须是安全的绝对 URL 路径。');
    }

    $decodedPath = rawurldecode($path);
    if (
        preg_match('//u', $decodedPath) !== 1
        || preg_match('/[?:#\x00-\x1F\x7F\\\\]/u', $decodedPath)
    ) {
        throw new DeploymentException('项目 HTTP 路径包含非法字符。');
    }

    $segments = explode('/', trim($decodedPath, '/'));
    foreach ($segments as $segment) {
        if ($segment === '' || $segment === '.' || $segment === '..') {
            throw new DeploymentException('项目 HTTP 路径不能包含相对路径段。');
        }
    }

    return '/' . implode('/', array_map('rawurlencode', $segments));
}

/**
 * @param string $label
 * @param string|null $default
 * @return string
 */
function promptValue($label, $default = null)
{
    $suffix = $default === null ? '' : ' [' . $default . ']';
    echo $label . $suffix . '：';
    $value = fgets(STDIN);
    if ($value === false) {
        throw new DeploymentException('无法读取终端输入。');
    }
    $value = trim($value);
    if ($value === '' && $default !== null) {
        return $default;
    }
    if ($value === '') {
        throw new DeploymentException($label . '不能为空。');
    }
    return $value;
}

/**
 * @param string $label
 * @param bool $default
 * @return bool
 */
function confirm($label, $default)
{
    echo $label . ($default ? ' [Y/n]：' : ' [y/N]：');
    $answer = fgets(STDIN);
    if ($answer === false) {
        return false;
    }
    $answer = strtolower(trim($answer));
    if ($answer === '') {
        return $default;
    }
    return in_array($answer, ['y', 'yes'], true);
}

/**
 * @param string $label
 * @return string|null
 */
function readHiddenValue($label)
{
    echo $label;

    if (DIRECTORY_SEPARATOR === '\\') {
        $script = <<<'POWERSHELL'
$secret = Read-Host -AsSecureString
$pointer = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secret)
try {
    $plain = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($pointer)
    [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($plain))
} finally {
    [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($pointer)
}
POWERSHELL;
        $process = proc_open(
            ['powershell.exe', '-NoLogo', '-NoProfile', '-Command', $script],
            [
                0 => ['file', 'php://stdin', 'r'],
                1 => ['pipe', 'w'],
                2 => ['file', 'php://stderr', 'w'],
            ],
            $pipes,
            null,
            null,
            ['bypass_shell' => true]
        );
        if (!is_resource($process)) {
            echo PHP_EOL;
            return null;
        }

        $encoded = trim(stream_get_contents($pipes[1]));
        fclose($pipes[1]);
        $code = proc_close($process);
        echo PHP_EOL;
        if ($code !== 0 || $encoded === '') {
            return $encoded === '' && $code === 0 ? '' : null;
        }
        $decoded = base64_decode($encoded, true);
        return $decoded === false ? null : $decoded;
    }

    $sttyMode = shell_exec('stty -g 2>/dev/null');
    if (!is_string($sttyMode) || trim($sttyMode) === '') {
        echo PHP_EOL;
        return null;
    }
    shell_exec('stty -echo 2>/dev/null');
    try {
        $value = fgets(STDIN);
    } finally {
        shell_exec('stty ' . escapeshellarg(trim($sttyMode)) . ' 2>/dev/null');
        echo PHP_EOL;
    }
    return $value === false ? null : rtrim($value, "\r\n");
}

/**
 * @param string $root
 * @param array $relativePaths
 * @param string $message
 */
function assertFilesExist($root, array $relativePaths, $message)
{
    $missing = [];
    foreach ($relativePaths as $relativePath) {
        $path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
        if (!file_exists($path)) {
            $missing[] = $relativePath;
        }
    }
    if ($missing !== []) {
        throw new DeploymentException($message . '：' . implode(', ', $missing));
    }
}

/**
 * @param string $message
 */
function say($message)
{
    echo '[部署] ' . $message . PHP_EOL;
}
