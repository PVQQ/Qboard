# 维护与排错

下面的命令适用于 [Docker 安装](docker.md)，在站点目录运行，服务名为 `xboard`。源码部署时去掉 `docker compose exec xboard`，在代码目录直接运行 `php artisan`。

## 备份什么

| 内容 | 位置 |
| --- | --- |
| 配置和密钥 | `.env`，其中的 `APP_KEY` 不能丢 |
| 数据库和文章里的图片 | `.docker/.data` 整个目录。使用 MySQL 时，数据库另外用自己的工具备份 |
| 主题、插件 | `storage/theme`、`plugins` |
| 队列中的任务 | Redis 卷 `redis-data`。实际名称前面有项目名，可以用 `docker volume ls` 查看 |
| 编排和反向代理配置 | `compose.yaml` 和反向代理的配置文件 |

备份放在站点目录以外，限制读取权限，并且至少在另一台机器上恢复过一次。恢复出来的站点会照常发送提醒，测试时请先断开外网，或者按[升级说明](xboard-upgrade.md#先检查旧站)隔离邮件、Telegram 和支付。

SQLite 最近写入的数据保存在 `database.sqlite-wal` 里，**只复制 `database.sqlite` 会丢数据**。请先停止站点，再复制整个目录：

```bash
docker compose stop xboard
sudo cp -a .docker/.data "../qboard-data-$(date +%F-%H%M)"
docker compose start xboard
```

恢复时先移走现有目录，再放回备份。直接覆盖会混入新旧两份数据。把下面的 `2026-01-31-0200` 换成要恢复的备份。

```bash
docker compose stop xboard
sudo mv .docker/.data "../qboard-data-old-$(date +%F-%H%M)" &&
sudo cp -a ../qboard-data-2026-01-31-0200 .docker/.data
docker compose start xboard
docker compose exec xboard php artisan cache:clear
```

最后一条命令清除缓存中较新的站点设置。

不想停机时，可以把数据库导出为压缩的 SQL 文件，作为额外的备份。看到“数据库成功备份到”才算完成。文件在容器内，重建容器时会丢失，要立即复制出来。

```bash
docker compose exec xboard php artisan backup:database
mkdir -p ../qboard-backup
docker compose cp xboard:/www/storage/backup/. ../qboard-backup
```

更新步骤见 [Docker 快速安装](docker.md#数据与更新)。每次更新前先备份。

## 常用命令

| 命令 | 作用 |
| --- | --- |
| `php artisan reset:password 邮箱` | 重置密码并显示新密码，同时退出该账号的所有登录 |
| `php artisan migrate:status` | 查看数据库升级是否完成 |
| `php artisan xboard:update` | 升级数据库、插件、主题和后台资源。容器启动时会自动运行 |
| `php artisan xboard:admin-assets` | 重新生成后台页面的资源 |
| `php artisan qboard:preflight` | 从 Xboard 迁移前检查节点，不修改数据 |
| `php artisan xboard:statistics --traffic` | 重新计算昨天的流量合计 |

例如：

```bash
docker compose exec xboard php artisan reset:password admin@example.com
```

## 日志

```bash
docker compose logs --tail=200 xboard
tail -n 100 "$(ls -t storage/logs/laravel-*.log | head -n 1)"
```

应用日志每天一个文件，保留 14 天。分享日志前，先遮掉域名、邮箱、订单号和密钥。

## 队列和定时任务

统计流量、发送邮件和 Telegram、重试没有开通的订单，都需要后台队列。仪表盘底部的「队列状态」显示正常时，说明队列在运行。Docker 镜像会自动启动队列和定时任务。

源码部署要自己保持两项运行：

- 用进程守护工具运行 `php artisan horizon`。
- 用 Cron 每分钟运行一次 `php artisan schedule:run`。使用 Octane 时不需要。

更新代码后要重启这些进程，否则它们仍在运行旧代码。

## 常见问题

### 忘记了后台地址

运行下面的命令，输出就是后台路径。

```bash
docker compose exec xboard php artisan tinker --execute="echo admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key'))));"
```

### 用户付了款，套餐没有开通

先在「订单管理」查看状态。仍为待支付时，说明没有收到有效的付款通知，按[收到钱但没有开通](payments.md#收到钱但没有开通)检查。显示开通中且一直不变时，检查队列。

### 用户的订阅里没有某个节点

依次检查：

1. 节点已打开「显隐」。
2. 用户套餐的权限组包含在节点的权限组中。
3. 节点没有达到自己的流量限制。
4. 用户在客户端更新过订阅。

### 节点显示红色

检查节点程序的面板地址、通讯密钥和编号，再查看节点日志。在节点服务器上确认能打开面板地址，反向代理没有拦截 `/api/v1/server/` 或 `/api/v2/server/`。

### 流量没有更新

节点按「节点配置」里的推送间隔上报，默认 60 秒。超过几分钟仍没有变化时，检查队列。节点和用户的统计分开计算，短时间内可能有差额，见[流量明细](traffic-detail.md#仪表盘排行)。

### 收不到邮件

用「邮件设置 › 发送测试邮件」查看具体错误。只有登录邮件收不到时，检查「站点网址」是否已经填写。

同一个邮箱连续输错 10 次验证码后，会锁定一小时。

### 更新后页面仍是旧的

强制刷新浏览器。仍是旧页面时，运行 `php artisan xboard:update`，再检查日志。看到 `The new plan and guide pages are not in use` 表示主题文件被替换过，网站正在使用主题自带的页面，见[用户端页面的代码](member-pages.md)。
