# 小易AI智能题库

多用户题库 SaaS：本地题库优先命中，未收录题目由 AI 实时作答并自动沉淀，越用越准。

原生 PHP + MySQL，无框架、无 Composer。

## 环境要求

- PHP 7.4 或 8.0+（PDO、mbstring、openssl、curl，图片功能需 gd 或 imagick）
- MySQL 5.7+（utf8mb4，题库表使用 ngram 全文索引）
- nginx / Apache，站点根指向本目录

## 快速部署

详见 [部署说明.md](部署说明.md)。要点：

1. 上传源码到站点根目录。
2. 建库并导入 `sql/install.sql`。
3. 在 `配置.md` 填入你自己的数据库名、用户、密码。
4. **⚠️ 修改站点密钥**：打开 `includes/config.php`，把 `APP_SECRET` 改成你自己随机生成的字符串，切勿使用示例值。
5. **⚠️ 修改默认管理员密码**：默认管理员 `admin / Admin@2026`，部署后立即登录修改。

## 功能

- 用户注册/登录（邮箱验证码）、卡密充值、邀请
- 题库搜索（全文索引）+ AI 兜底作答（多供应商可配）
- 图片识题、API Key 开放接口
- 管理后台：用户、题库、卡密、AI 供应商、站点设置

## 第三方资源

前端使用了 Bootstrap、jQuery、Material Design Icons 等开源库，版权归原作者，遵循其各自许可证。

## 许可证

AGPL v3 License，见 [LICENSE](LICENSE)。
