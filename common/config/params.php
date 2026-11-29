<?php

/**
 * 前后台公共参数及应用入口地址。
 *
 * @author 谭锦睿 2412771
 * @date 2026-11-27
 */

return [
    'adminEmail' => 'admin@example.com',
    'supportEmail' => 'support@example.com',
    'senderEmail' => 'noreply@example.com',
    'senderName' => 'Example.com mailer',
    'user.passwordResetTokenExpire' => 3600,

    // WorldCup2026 前后台应用入口。
    'frontendBaseUrl' => '/worldcup2026/frontend/web/index.php',
    'backendBaseUrl' => '/worldcup2026/backend/web/index.php',
];