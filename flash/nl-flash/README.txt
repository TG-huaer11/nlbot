闪租能量 — 覆盖上传说明
================================

这个压缩包只新增「白名单闪租」，不要覆盖原来的机器人目录。

1. 解压后得到 flash 文件夹。
2. 上传到网站，例如：
   /www/wwwroot/mcy-shop-main/nl/flash/
   上传后应能看到 flash/index.php、flash/admin.php、flash/config.php。
3. 编辑 flash/config.php，填宝塔里同一个 MySQL 的库名、用户、密码。
4. 浏览器打开：
   https://你的域名/nl/flash/admin.php
   第一次会要求设置后台口令（至少 6 位）。口令只存数据库。
5. 在后台保存：
   - 单笔价格、能量数量（至少 30000）、时长
     时长只能是 15minutes / 1h / 1day / 3day
   - 微度 API Key 和 Secret
     默认地址 https://weidubot.cc
     默认路径 /api/v2/buy_energy
   - 白名单 Telegram 数字 ID 和剩余笔数
6. 先不要勾「实盘」。用白名单 ID 在
   https://你的域名/nl/flash/
   走一笔，确认额度和价格。
7. 点「查询微度余额」。能看到 TRX / USDT 余额，再勾实盘。
   若返回 403，到微度后台把这台服务器的出口 IP 加白。
8. 实盘下单会 POST 表单：
   count=能量数量&period=1h&address=T开头地址
   请求头：
   x-api-key
   x-timestamp   当前 UNIX 秒
   x-signature   HMAC-SHA256(API Key + 时间戳, Secret) 的小写十六进制
   只有返回 code = 1 才算成功。失败会把额度退回。

机器人菜单可以链到：
https://你的域名/nl/flash/?tg=用户数字ID

密钥不会出现在用户页面。config.php 和 lib.php 被 .htaccess 拒绝直接打开。
