# 内置 Composer

本目录保存课程交付部署程序使用的 Composer PHAR。部署程序优先使用用户通过
`--composer` 指定的版本；未指定时使用此处的内置版本。

- 文件：`composer.phar`
- 版本：Composer 2.10.3
- 发布日期：2026-08-27
- 官方来源：<https://getcomposer.org/download/2.10.3/composer.phar>
- 官方发布记录：<https://getcomposer.org/download/>
- SHA-256：`7a2d379d5b8ffdaa028580ef26494c36d2feef4b178d3dd1473a4dbc5e17c8d6`
- 许可证：MIT，见 `COMPOSER-LICENSE.txt`

该 PHAR 已使用项目要求的 PHP 8.0.30 执行 `--version`，并与 Composer 官方发布页
列出的 SHA-256 校验值核对一致。项目不会自动下载或升级 Composer。
