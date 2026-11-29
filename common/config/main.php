<?php

/**
 * 公共组件、缓存与 RBAC 配置。
 *
 * @author 谭锦睿 2412771
 * @date 2026-11-20
 */

return [
    'aliases' => [
        '@bower' => '@vendor/bower-asset',
        '@npm'   => '@vendor/npm-asset',
    ],
    'vendorPath' => dirname(dirname(__DIR__)) . '/vendor',
    'components' => [
        'cache' => [
            'class' => 'yii\caching\FileCache',
        ],
        'authManager' => [
            'class' => 'yii\rbac\DbManager',
            'db' => 'db',
        ],
    ],
];
