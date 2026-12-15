# NLBot 安全加固版

## 主要安全改进

1. **敏感信息入库**
   - Bot Token、管理员用户名、密码哈希、谷歌验证密钥全部存储在数据库 `settings` 表中。
   - 前端页面不再展示任何密钥或明文密码。

2. **谷歌验证器 (TOTP)**
   - 登录时必须输入 6 位动态验证码（强烈推荐启用）。
   - 初始化时自动生成密钥并显示二维码。

3. **密码安全**
   - 使用 `PASSWORD_ARGON2ID` 高强度哈希存储。
   - 登录失败限速（5次/15分钟）。

4. **会话与传输安全**
   - Session Cookie: HttpOnly + SameSite=Strict + Secure（HTTPS时）。
   - 登录成功后重新生成 Session ID。
   - 响应头防护（XSS、点击劫持等）。

5. **初始化流程**
   - 首次部署访问 `/admin/setup.php` 进行配置。
   - 配置完成后**务必删除** `admin/setup.php`。

## 部署步骤

1. 将本压缩包内容覆盖到网站目录。
2. 修改 `config.php` 中的数据库连接信息（`$DB` 数组）。
3. 确保数据库用户有创建表的权限（会自动创建 `settings` 表）。
4. 访问 `https://你的域名/admin/setup.php` 完成初始化。
5. 用 Google Authenticator 扫描二维码。
6. **删除** `admin/setup.php`。
7. 正常访问 `/admin/login.php` 登录。

## 注意事项

- 必须使用 HTTPS 部署，否则 Cookie Secure 标志无法生效。
- Bot Token 一旦保存后不会在任何页面回显。
- 如需修改密码或重新绑定谷歌验证，可直接操作数据库 `settings` 表，或自行扩展设置页面。
- 建议定期更换 Bot Token（通过 @BotFather）。

## 文件说明

- `config.php`：仅含数据库连接 + 安全头 + 从 DB 加载配置。
- `lib/TOTP.php`：纯 PHP 谷歌验证实现。
- `admin/setup.php`：一次性初始化（完成后删除）。
- `admin/login.php`：支持用户名+密码+TOTP。
