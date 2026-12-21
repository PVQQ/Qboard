# 在 1Panel 上把现有 Xboard 迁到 Qboard

**能否直接换镜像，取决于容器里运行的代码来自哪里。** 如果只挂载了配置和数据，通常可以沿用原编排，换镜像后重建容器。如果把整个站点目录挂载到了 `/www`，宿主机上的旧代码会盖住镜像里的新版本。

本文以 `ghcr.io/pvqq/qboard:latest` 为例。镜像发布后，生产环境请固定到已验证的镜像摘要。迁移前记下当前镜像的版本或摘要，方便回退。全新安装请看 [1Panel 安装指南](en/installation/1panel.md)。

## 1. 确认部署方式

在 1Panel 的「容器」中打开 Xboard，查看挂载的**容器路径**。也可以在宿主机终端运行以下只读命令。

```bash
docker ps --format 'table {{.ID}}\t{{.Image}}'
```

找到 Xboard 容器后，用它的 ID 替换下面的示例值。第二条命令只输出容器内的挂载位置。

```bash
container='替换为容器ID'
docker inspect --format '{{range .Mounts}}{{println .Destination}}{{end}}' "$container"
```

| 部署方式 | 怎么迁 |
| --- | --- |
| 单容器，只挂载 `/www/.env`、`/www/.docker/.data`、`/www/storage/logs`、`/www/storage/theme`、`/www/plugins`、`/data` 等配置和数据 | 做完第 2 步备份，再按第 3 步换镜像。 |
| 挂载了整个 `/www`，或覆盖了 `app`、`vendor`、`plugins-core`、`public`、单个 PHP 文件 | 对照 [1Panel 编排示例](../compose.1panel.sample.yaml) 在副本中拆分挂载。保留数据库文件、上传内容、主题、插件和自定义规则，确认应用代码及前端资源由新镜像提供。保留旧目录供回退。 |
| Web、队列、定时任务或 WebSocket 分开部署 | 统一所有运行 Xboard 代码的服务版本。先停旧进程，让一个实例完成数据库迁移，再启动其余实例。保留数据库、Redis 和反向代理的原镜像。 |
| OpenResty 直接把站点请求交给 PHP 运行环境 | 另建 Xboard 编排，先用数据库副本验证。切换时停掉旧站点的 Web、队列和定时任务，完成最终备份，接入正式数据并迁移。验收通过再切换反向代理。不要替换共用的 PHP 运行环境。 |

排查问题时只分享必要的容器路径。请先遮掉域名、主机名和其他站点标识，切勿公开完整的 `docker inspect` 输出、日志、环境文件或支付后台截图。

## 2. 备份和试迁

1. 保存编排文件、项目名、反向代理配置和原 `.env`。备份数据库、Redis、持久化卷、上传文件、主题及自定义代码。把备份放在站点目录之外，限制读取权限。
2. 用隔离的数据库、Redis 和文件副本试迁，关闭对外通知和真实支付。确认备份能恢复。邮箱规范化迁移遇到重复或过长的邮箱时会停止，请先核实账号归属。
3. 使用 Stripe 的站点，先备份 `plugins/Stripe/` 和自定义的 `app/Http/Controllers/V1/Guest/PaymentController.php`。旧插件 1.0.27 创建的 Checkout 金额可能未包含渠道手续费，开启过手续费的站点要逐笔核对未完成付款。
4. 切换前暂停新下单，保留在途付款的回调接收能力。核对 Stripe 投递记录和队列，待处理完成后暂停业务写入，做最后一次一致性备份。避免新旧两套服务同时处理正式订单。

> 迁移已有站点时保留原 `APP_KEY`、数据库连接、卷名和网络。不要运行 `xboard:install`、`key:generate` 或 `docker compose down -v`。

### 检查旧站的节点接入方式

在**试迁编排**中指定新镜像，确认 `.env`、数据库、Redis 和挂载都指向副本。服务名以 `xboard` 为例，先绕过默认启动脚本，单独执行只读检查。

```bash
docker compose run --rm --no-deps --entrypoint php xboard /www/artisan qboard:preflight
```

如果检测到机器绑定或仍启用的托管服务器，先用原面板把这些节点改为独立接入。逐个核对节点编号、协议和端口，确认能拉取用户、上报流量，再解除旧绑定并停用托管服务器。重新备份、试迁。不要直接删表或清空绑定列。

检查要求已有统一节点表 `v2_server`。还在按协议分表的早期版本，请先在隔离副本上用兼容的旧版本完成节点表迁移，再试迁 Qboard。旧站的 `code` 可能跨协议重复，V2 查询优先按 `code` 匹配，务必检查节点实际拿到的配置。

新编排示例按 HTTP 对接，关闭了常驻 WebSocket 服务。如果节点依赖 WebSocket，保留 `ENABLE_WS_SERVER=true` 和 `/ws` 反向代理。原有编排不指定这个变量时，镜像仍默认启用它。

## 3. 单容器换镜像

在 1Panel 的「容器 → 编排」中编辑**原项目**，只改 Xboard 服务的镜像行，保留原来的端口、挂载、网络和环境变量。

```yaml
image: ghcr.io/pvqq/qboard:latest
```

保存、拉取新镜像并重建容器。只重启原容器仍会使用旧镜像。

用命令行管理时，在原项目目录执行 `docker compose ps`，确认列出了现有容器。以下命令适用于服务名为 `xboard` 的编排。已在 1Panel 重建过容器的，可以跳过这两条命令。

```bash
docker compose pull xboard &&
docker compose up -d --no-deps --force-recreate xboard
```

### 确认数据库升级成功

默认启动脚本在 `/www/.env` 中读到单独一行 `INSTALLED=true` 或 `INSTALLED=1` 时，会运行 `xboard:update`。预检、后台资源生成或数据库迁移失败时，启动脚本会退出。配置了自动重启的容器可能反复重启。先停掉失败的实例，保留日志和备份，查明原因后再重建。

```bash
docker compose logs --tail=160 xboard
docker compose exec -T xboard php artisan migrate:status
```

确认日志没有更新失败警告，后台资源生成成功，以下迁移均显示 `Ran`。

- `2026_11_02_000001_normalize_user_email_identity`
- `2026_12_20_000001_add_payment_attempt_to_orders`
- `2026_12_20_000002_add_node_traffic_cycle`
- `2026_12_20_000003_create_user_node_traffic`

若容器运行中但跳过了更新，先检查启动入口、挂载、数据库连接和安装标记。排除原因并确认没有其他迁移进程后，才手动执行 `docker compose exec -T xboard php artisan xboard:update --no-interaction`，再检查迁移状态。

## 4. 沿用 Stripe 收款渠道

未使用 Stripe 的站点可跳到第 5 步。

1. **保留原渠道和 UUID。** 渠道配置存在数据库的 `v2_payment` 表中。新版优先加载 `plugins-core/Stripe`。不要卸载原插件、删除渠道或把旧支付控制器覆盖回去。
2. **检查插件登记版本。** 容器升级后，数据库里的登记版本仍可能是 1.0.27。在「插件管理」找到 Stripe Checkout，若有升级提示，点击「升级」至 1.1.0。核对插件和「支付管理」里的原渠道是否都已启用。
3. **核对配置。** 检查币种、商品名称、付款方式、正式 API 密钥、Webhook 签名密钥以及手续费。旧配置默认使用正式环境。站点和渠道的币种代码必须一致，例如美元填 `USD`，显示符号可以填 `$`。
4. **核对回调。** 原账户、通知地址和 UUID 都没变时，沿用原 Webhook 端点及签名密钥。核对后台显示的通知地址与 Stripe 一致，反向代理须保留原始请求体和 `Stripe-Signature` 请求头。旧订单可能需要查询 PaymentIntent，在途款项处理完前保留原账户的读取权限。
5. **检查通知。** 需要收款提醒时，启用内置 Telegram 插件及收款通知。验证完成后把旧 `plugins/Stripe/` 移到站点和插件扫描目录之外留档，保留其他插件。

Stripe 端点应订阅以下完整对象事件。

- `checkout.session.completed`
- `checkout.session.async_payment_succeeded`
- `checkout.session.async_payment_failed`

在独立测试站验证付款、取消、手续费和重复通知。详细说明见 [Stripe Checkout 收款](stripe.md)。

## 5. 验收与回退

- 检查管理员和用户登录、旧订阅链接、节点上报、队列及定时任务。按需统一各实例的[流量统计时区](traffic-calendar.md)。
- 恢复下单后核对首笔实际收款的金额、Webhook 投递、订单状态和套餐开通结果。浏览器跳回订单页只能说明跳转成功。
- 如果需要回退，先停止新版写入。尚未产生新业务数据时，一起恢复旧镜像、编排、插件、配置及对应备份。邮箱迁移可能已经改写数据，只换回旧镜像无法还原原始邮箱。
- 如已发生新付款或用户数据变化，先保留当前数据并对账。直接恢复旧备份会丢失切换后的记录。
