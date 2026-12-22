<?php
declare(strict_types=1);

/**
 * 上传后只改这四项，改成宝塔里同一个 MySQL。
 * 不要把本文件暴露到公网；目录里的 .htaccess 会拒绝直接访问。
 */
return [
    'host' => '127.0.0.1',
    'name' => '请改成数据库名',
    'user' => '请改成数据库用户',
    'pass' => '请改成数据库密码',
];
