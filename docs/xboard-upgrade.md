# 从 Xboard 升级到 Qboard

Qboard 沿用 Xboard 的数据库和 `xboard:update` 命令。首次切换请保留原站，先在副本上完整演练。不要在旧站运行 `xboard:install`、`key:generate`、`migrate:fresh` 或 `docker compose down -v`。

| 当前部署 | 入口 |
| --- | --- |
| Docker Compose 单容器、宝塔 Docker | [替换应用镜像](#docker-compose) |
| 1Panel | [检查挂载、切换和回退](1panel-migration.md) |
| 多个应用容器 | [分离部署](#分离部署) |
| Git、宝塔 PHP、手动部署 | [新目录部署](#源码部署) |

## 已验证的范围

[迁移测试](https://github.com/PVQQ/Qboard/actions/workflows/xboard-upgrade.yml) 使用 [Xboard d826a3b](https://github.com/cedar2025/Xboard/tree/d826a3b32f73bde24acce2a3ab033c6538ce121d) 的迁移文件分别创建 MySQL 8.4 和 SQLite 数据库，写入一名测试用户，连续执行两次升级，核对密码哈希、UUID、订阅令牌、余额、流量和到期时间。其他版本、真实节点、自装插件和支付网关仍需在副本上验证。

## 先检查旧站

- 需要统一节点表 `v2_server`。还在按协议分表的旧站，请先在副本上通过兼容的 Xboard 版本完成合表。V2board 导入是另一条迁移路径。
- Qboard 支持独立节点。原站用了「服务器管理」时，先在 Xboard 中逐个改为独立接入，验证拉取和上报，再解除机器绑定并停用托管服务器。不要直接改表。预检只检查这些条件，不能保证所有插件和自定义表都兼容。
- 记录当前源码版本或镜像摘要、服务名、项目名、卷、端口、网络和反代配置。备份数据库、Redis、原 `.env`、`.docker/.data`、`storage`、主题和自装插件，保存到站点目录外。SQLite 默认在 `.docker/.data/database.sqlite`，请停写后连同 `-wal` 和 `-shm` 文件一起复制。确认能恢复。保留 `APP_KEY`、站点 URL、订阅路径、支付 UUID、通信密钥和统计时区。
- 试迁使用单独的数据库、Redis 和文件副本。隔离出站支付、邮件、Telegram 和生产节点。正式切换前停止新下单，等在途付款和任务处理完，特别是加密货币账单。再暂停入口写入、队列和定时任务，做最终备份。只让一个实例迁移。
- 检查旧的 Stripe 插件与自定义回调，避免覆盖内置插件。切换前核实[币种](admin-currency.md)、[Stripe 密钥和回调](stripe.md)及[统计时区](traffic-calendar.md)。邮件登录需要正确的站点地址。

## Docker Compose

在**原 Compose 项目目录**操作，沿用原来的 `-p`、`-f` 和环境文件参数。下文服务名为 `xboard`，实际名称用第一条命令确认。只有在原实例运行时才能用第二条命令查挂载。

```bash
docker compose ps
docker inspect --format '{{.Config.Image}} {{.Image}}{{range .Mounts}}{{println}}  {{.Destination}}{{end}}' "$(docker compose ps -q xboard)"
```

保留 `/www/.env`、`/www/.docker/.data`、`/www/storage/theme`、上传目录、插件和 `/data` 等数据挂载。若覆盖整个 `/www`、`vendor`、`public` 或 `plugins-core`，先在副本中拆分挂载，否则容器仍会加载旧代码。原站使用 WebSocket 时保留 `ENABLE_WS_SERVER=true` 和 `/ws` 代理。

先在试迁项目拉取镜像。把第二条命令输出的完整 `ghcr.io/pvqq/qboard@sha256:…` 填到原应用服务的 `image`，正式切换时使用同一摘要。不要覆盖原编排或改数据库服务。

```bash
docker pull ghcr.io/pvqq/qboard:latest
docker image inspect ghcr.io/pvqq/qboard:latest --format '{{index .RepoDigests 0}}'
```

在原服务下修改这一行，删除该服务旧的 `build` 或覆盖启动入口的旧命令。下例使用滚动标签，生产环境换成上一步的摘要。

```yaml
services:
  xboard:
    image: ghcr.io/pvqq/qboard:latest
```

以下命令只检查配置和节点，绕过会自动升级的入口。外部数据库需已启动。确认挂载的 `.env` 是文件，含原密钥和单独一行 `INSTALLED=true` 或 `INSTALLED=1`。若缺失，先检查原站配置与挂载，禁止重新安装。

```bash
docker compose config --quiet &&
docker compose pull xboard &&
docker compose run --rm --no-deps --entrypoint php xboard /www/artisan qboard:preflight
```

预检通过、旧应用停止写入且最终备份就绪后，再重建。默认入口会执行 `xboard:update`。只重启旧容器不会切换镜像。

```bash
docker compose up -d --no-deps --force-recreate xboard
docker compose logs --tail=120 xboard
docker compose exec -T xboard php artisan migrate:status
```

确认日志包含「更新完毕」，没有反复重启，迁移均为 `Ran`。预检、后台资源生成或迁移失败时立即停下，排查后再继续。邮箱规范化冲突需要先核实账户归属。

## 分离部署

将 Web、Horizon、定时任务和 WebSocket 的应用镜像统一固定为同一摘要。保留原数据库、Redis 和反代。以下服务名对应 [分离编排](../compose.split.sample.yaml)，外部 Redis 要能从应用容器访问。先停所有旧应用进程，保持入口维护状态。

```bash
docker compose pull web horizon ws-server
docker compose stop horizon ws-server web
docker compose run --rm --no-deps --entrypoint php web /www/artisan qboard:preflight &&
docker compose up -d --no-deps --force-recreate web
docker compose logs --tail=120 web
docker compose exec -T web php artisan migrate:status
```

确认 Web 完成更新后，依次重建 `horizon` 和 `ws-server`，每次等前一个容器完成启动检查。默认入口会重复检查迁移。另有调度器时只启动一份。未使用的服务可省略。

## 源码部署

使用 PHP 8.2.37 或更高的兼容补丁版、Composer 2、Git 和 Redis。用站点账户在原站旁新建目录。不要在旧 Xboard 仓库直接切换远端并强制重置。下面以 `v1.0.0` 为例，从正式版创建本地 `main` 分支，方便后续快进更新。记录试迁提交，正式部署使用同一个提交。

```bash
git clone --branch v1.0.0 --recurse-submodules https://github.com/PVQQ/Qboard.git Qboard &&
cd Qboard &&
git switch -c main &&
git rev-parse HEAD &&
composer install --no-dev --prefer-dist --no-interaction &&
composer check-platform-reqs --no-dev
```

恢复原 `.env`，试迁时先把数据库、Redis、站点地址改到隔离环境。按原相对路径恢复数据库文件和上传内容，检查自装插件、主题兼容性。保留新代码的 `vendor`、`bootstrap/cache` 和内置插件。确保运行账户可写 `storage`、`bootstrap/cache`、`public/assets`、`public/theme`、`plugins` 及数据目录。

```bash
php artisan qboard:preflight
```

预检成功并完成停写和最终备份后执行。使用本地公开存储且没有软链接时另运行 `php artisan storage:link`。

```bash
php artisan xboard:update --no-interaction &&
php artisan migrate:status
```

将站点根目录指向新目录的 `public`，更新队列、计划任务、Octane 和 WebSocket 的工作目录并重启。检查旧进程已退出。后续升级可重新部署已验证的提交，重复上述检查。

### 后续更新 Qboard 源码

仅适用于已经安装 Qboard 的 Git 工作目录。使用站点账户，在原 `main` 分支上操作。先备份、试迁并暂停写入。需要 Bash、Git、PHP、flock 和 Composer 2（全局命令或自行校验的 `composer.phar`）。Docker 用户请按上面的镜像步骤更新。

```bash
bash update.sh v1.0.0
```

指定正式版时脚本只快进到该版本。省略版本号会跟随 `origin/main` 开发分支。脚本不会丢弃已跟踪文件的本地修改，不会强制回退或放宽数据目录权限。出现错误时保持停写，检查失败步骤。代码、依赖或数据库可能已部分更新，修复后重试同一版本或恢复一致的备份。成功后重启应用和后台进程。

## 验收与回退

1. 先保持维护状态，核对管理员登录、抽样用户的余额、套餐、到期时间、流量、原订阅链接和历史订单。验证每个节点拿到的编号、协议和端口，测试用户拉取和流量上报。
2. 检查队列、定时任务、统计日界线和媒体文件。用测试模式验证付款、取消和重复回调，再放开入口。网关模拟测试不能代替实际商户配置验证。
3. 如果失败，停止 Qboard 全部写入和后台进程。保留失败现场，恢复配套的旧数据库、Redis、持久化文件、原密钥和原代码或镜像。若已经接收新付款、注册或流量，先导出核对并补记，禁止直接覆盖。确认旧站正常后恢复流量。只换回旧镜像无法撤销数据库迁移。
