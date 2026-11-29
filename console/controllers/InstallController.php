<?php

/**
 * 首次部署时安全创建本地管理员账号并完成 RBAC 授权。
 *
 * @author 谭锦睿 2412771
 * @date 2026-11-30
 */

namespace console\controllers;

use common\models\User;
use frontend\models\SignupForm;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;
use yii\rbac\DbManager;

class InstallController extends Controller
{
    /** @var string|null */
    public $username;

    /** @var string|null */
    public $email;

    const ROLE_ADMIN = 'admin';

    const REQUIRED_PERMISSIONS = [
        'managePortal',
        'manageNews',
        'manageFootball',
    ];

    /**
     * 允许部署程序通过非敏感命令行选项提供账号资料。
     *
     * @param string $actionID
     * @return array
     */
    public function options($actionID)
    {
        return array_merge(parent::options($actionID), ['username', 'email']);
    }

    /**
     * 交互创建初始管理员，并在同一事务内分配 admin 角色。
     *
     * @return int
     */
    public function actionAdmin()
    {
        if (!$this->interactive) {
            $this->stderr('管理员初始化必须在交互模式下执行。' . PHP_EOL);
            return ExitCode::USAGE;
        }

        $authManager = Yii::$app->getAuthManager();
        if (!$authManager instanceof DbManager) {
            $this->stderr('authManager 未配置为 yii\\rbac\\DbManager。' . PHP_EOL);
            return ExitCode::CONFIG;
        }

        $role = $authManager->getRole(self::ROLE_ADMIN);
        if ($role === null) {
            $this->stderr('数据库中缺少 admin 角色，请确认已经导入 data/install.sql。' . PHP_EOL);
            return ExitCode::CONFIG;
        }

        foreach (self::REQUIRED_PERMISSIONS as $permissionName) {
            $permission = $authManager->getPermission($permissionName);
            if ($permission === null) {
                $this->stderr('数据库中缺少必要权限：' . $permissionName . PHP_EOL);
                return ExitCode::CONFIG;
            }
        }

        $username = $this->username !== null
            ? trim($this->username)
            : trim($this->prompt('管理员用户名：', ['required' => true]));
        $email = $this->email !== null
            ? trim($this->email)
            : trim($this->prompt('管理员邮箱：', ['required' => true]));
        $form = new SignupForm();
        $form->username = $username;
        $form->email = $email;
        $form->password = 'temporary-password-for-account-validation';
        if (!$form->validate(['username', 'email'])) {
            foreach ($form->getFirstErrors() as $attribute => $message) {
                $this->stderr($form->getAttributeLabel($attribute) . '：' . $message . PHP_EOL);
            }
            return ExitCode::DATAERR;
        }

        $password = null;
        $confirmation = null;
        $passwordAccepted = false;
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $password = $this->readHiddenValue('管理员密码：');
            $confirmation = $this->readHiddenValue('再次输入管理员密码：');
            if ($password === null || $confirmation === null) {
                $form->password = '';
                $this->clearSecret($password);
                $this->clearSecret($confirmation);
                $this->stderr('无法安全读取密码，管理员创建已取消。' . PHP_EOL);
                return ExitCode::UNAVAILABLE;
            }
            if (!hash_equals($password, $confirmation)) {
                $this->stderr('两次输入的密码不一致，请重试（剩余 ' . (3 - $attempt) . ' 次）。' . PHP_EOL);
                $this->clearSecret($password);
                $this->clearSecret($confirmation);
                continue;
            }

            $form->clearErrors('password');
            $form->password = $password;
            if ($form->validate(['password'])) {
                $passwordAccepted = true;
                break;
            }
            foreach ($form->getErrors('password') as $message) {
                $this->stderr('密码：' . $message . PHP_EOL);
            }
            $form->password = '';
            $this->clearSecret($password);
            $this->clearSecret($confirmation);
            if ($attempt < 3) {
                $this->stderr('请重新设置管理员密码（剩余 ' . (3 - $attempt) . ' 次）。' . PHP_EOL);
            }
        }
        if (!$passwordAccepted) {
            $this->stderr('管理员密码重试次数已用尽，未创建账号。' . PHP_EOL);
            return ExitCode::DATAERR;
        }

        $transaction = Yii::$app->db->beginTransaction();

        try {
            // 再次在事务内检查，避免覆盖或并发创建已有账号。
            $existingUser = User::find()
                ->where(['or', ['username' => $username], ['email' => $email]])
                ->one();
            if ($existingUser !== null) {
                throw new \RuntimeException('用户名或邮箱已经存在，不会覆盖现有账号。');
            }

            $user = new User();
            $user->username = $username;
            $user->email = $email;
            $user->status = User::STATUS_ACTIVE;
            $user->setPassword($password);
            $user->generateAuthKey();

            if (!$user->save(false)) {
                throw new \RuntimeException('管理员账号保存失败。');
            }

            if ($authManager->getAssignment(self::ROLE_ADMIN, (string) $user->id) !== null) {
                throw new \RuntimeException('新账号出现意外的重复角色分配。');
            }

            $authManager->assign($role, (string) $user->id);

            foreach (self::REQUIRED_PERMISSIONS as $permissionName) {
                if (!$authManager->checkAccess((string) $user->id, $permissionName)) {
                    throw new \RuntimeException('admin 角色未获得必要权限：' . $permissionName);
                }
            }

            $transaction->commit();
        } catch (\Throwable $exception) {
            if ($transaction->isActive) {
                $transaction->rollBack();
            }

            $form->password = '';
            $this->clearSecret($password);
            $this->clearSecret($confirmation);
            $message = $exception instanceof \RuntimeException
                ? $exception->getMessage()
                : '数据库事务执行失败。';
            $this->stderr('管理员创建失败：' . $message . PHP_EOL);
            return ExitCode::DATAERR;
        }

        $form->password = '';
        $this->clearSecret($password);
        $this->clearSecret($confirmation);
        $this->stdout(
            '管理员创建成功，账号 ID 为 ' . $user->id
            . '，admin 角色及三个业务权限均已验证。'
            . PHP_EOL
        );

        return ExitCode::OK;
    }

    /**
     * 从当前终端隐藏读取敏感值。
     *
     * @param string $label
     * @return string|null
     */
    private function readHiddenValue($label)
    {
        $this->stdout($label);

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

            $command = [
                'powershell.exe',
                '-NoLogo',
                '-NoProfile',
                '-Command',
                $script,
            ];
            $descriptors = [
                0 => ['file', 'php://stdin', 'r'],
                1 => ['pipe', 'w'],
                2 => ['file', 'php://stderr', 'w'],
            ];
            $process = proc_open(
                $command,
                $descriptors,
                $pipes,
                null,
                null,
                ['bypass_shell' => true]
            );
            if (!is_resource($process)) {
                $this->stdout(PHP_EOL);
                return null;
            }

            $encoded = trim(stream_get_contents($pipes[1]));
            fclose($pipes[1]);
            $exitCode = proc_close($process);
            $this->stdout(PHP_EOL);

            if ($exitCode !== 0 || $encoded === '') {
                return $exitCode === 0 && $encoded === '' ? '' : null;
            }

            $decoded = base64_decode($encoded, true);
            return $decoded === false ? null : $decoded;
        }

        $sttyMode = shell_exec('stty -g 2>/dev/null');
        if (!is_string($sttyMode) || trim($sttyMode) === '') {
            $this->stdout(PHP_EOL);
            return null;
        }

        shell_exec('stty -echo 2>/dev/null');
        try {
            $value = fgets(STDIN);
        } finally {
            shell_exec('stty ' . escapeshellarg(trim($sttyMode)) . ' 2>/dev/null');
            $this->stdout(PHP_EOL);
        }

        return $value === false ? null : rtrim($value, "\r\n");
    }

    /**
     * 尽早覆盖进程内的明文密码变量。
     *
     * @param string $value
     */
    private function clearSecret(&$value)
    {
        if (is_string($value) && $value !== '') {
            $value = str_repeat("\0", strlen($value));
        }
        $value = '';
    }
}
