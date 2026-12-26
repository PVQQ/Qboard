# Qboard

Qboard 是基于 [Xboard](https://github.com/cedar2025/Xboard) 的订阅管理面板。你可以给用户分配套餐和节点，按节点核对流量，用 Stripe 收款。

**[使用手册](https://pvqq.github.io/Qboard/)**：安装、升级、收款、节点和排错，带截图和搜索。

[![套餐页，三个套餐并排比较，可以切换付款周期](docs/images/plans.webp)](docs/plans.md)

## 界面

| 下单时由服务器计算总价 | 按标题跳转、一键复制的使用文档 |
| --- | --- |
| [![下单页，选择周期并使用优惠码](docs/images/checkout.webp)](docs/plans.md) | [![使用文档，右侧是目录](docs/images/guide.webp)](docs/content.md) |

用户端页面适应手机屏幕，支持深色模式和八种语言。

[![手机上的套餐页、下单页和使用文档](docs/images/mobile.webp)](docs/plans.md)

| 后台首页 | 文章、公告、套餐和条款的可视化编辑器 |
| --- | --- |
| [![后台首页，显示收入、用户和流量](docs/images/admin-dashboard.webp)](docs/first-steps.md) | [![可视化编辑器](docs/images/admin-guide.webp)](docs/content.md) |
| **节点状态、倍率和流量** | **套餐内容逐项标明** |
| [![节点列表](docs/images/admin-nodes.webp)](docs/nodes.md) | [![套餐的功能列表](docs/images/admin-plan-features.webp)](docs/plans.md) |

**已有站点请先用备份试迁。** 自动化测试覆盖 Xboard `d826a3b` 的 MySQL 和 SQLite 迁移。真实节点、支付网关和自装插件仍需单独验证。请保留原站点、数据库和密钥，等试迁和回退都验证通过后再切换。

## 安装与升级

[正式版本](https://github.com/PVQQ/Qboard/releases) · [Docker 镜像](https://github.com/PVQQ/Qboard/pkgs/container/qboard) · [版本选择](https://pvqq.github.io/Qboard/docker.html#选择镜像版本)

Docker 的 `latest` 跟随最新正式版，`main` 跟随开发分支。生产环境请固定验证过的版本或摘要。

| 使用场景 | 操作指南 |
| --- | --- |
| 已有 Xboard | [Docker Compose、分离部署和源码升级](docs/xboard-upgrade.md) · [1Panel 迁移](docs/1panel-migration.md) |
| 全新站点 | [Docker 快速安装](docs/docker.md) · [开站设置](docs/first-steps.md) |
| 节点通知、登录提醒和到期提醒 | [Telegram 通知](docs/telegram.md) |
| 备份、更新和常见问题 | [维护与排错](docs/maintenance.md) |

已有站点请保留原 `.env`、`APP_KEY`、数据库和持久化目录。先运行 `php artisan qboard:preflight` 检查节点，再按部署方式升级。不要在旧站执行安装命令。

## 节点与订阅

在「节点管理」中设置协议、端口和权限组。用户更新订阅时，会拿到自己有权使用的节点。

使用 XrayQ 时，在节点端填写面板地址、通信密钥和节点编号。一台主机可以运行多个节点，每个节点单独填写编号。旧站可能保留了分协议的编号（`code`）。当前接口会优先匹配 `code`，再匹配 `id`。V2 不按协议筛选，请逐个核对实际返回的协议、端口和连接参数。编号有冲突时先沿用原来的对接方式。

Qboard 只保留独立节点。原「服务器管理」中的机器令牌、批量部署和主机负载监控已移除。用同一台服务器跑多个独立节点不受影响。

[连接节点](docs/nodes.md)

## 流量对账

[<img src="docs/images/admin-traffic.webp" alt="点开节点，查看用量最多的用户" width="520">](docs/traffic-detail.md)

- **某个节点的流量突然升高**，在仪表盘点节点名，查看同一时段内哪些用户用得最多。
- **用户问额度扣在哪里**，点用户邮箱，按节点查看实际流量和扣费流量。比如用户在两倍倍率的节点用了 1 GB，套餐会扣 2 GB。
- **节点每月有固定额度**，在节点设置里选择重置日。重置只清零该节点当前周期的计数，用户已用额度和历史排行都会保留。

流量按面板的统计时区归入每天的报表。旧数据如果只保存了总量，明细里会单列无法归属到具体节点的部分。

[查看流量明细](docs/traffic-detail.md) · [设置统计时区和重置日](docs/traffic-calendar.md)

## 收款

先设置站点币种，再配置支付渠道。例如用美元收款，币种填 `USD`，符号填 `$`。修改符号不会换算价格或历史订单。

支付渠道配置好后，用测试订单检查付款、通知和套餐开通。再重发一次相同的付款通知，确认同一笔订单只开通一次。

[站点币种](docs/admin-currency.md) · [Stripe Checkout](docs/stripe.md) · [其他支付渠道](docs/payments.md)

## 套餐、使用文档和条款

文章、公告、套餐和条款都在独立的页面中用可视化编辑器编写。一篇文章只需写一次，使用其他语言的用户可以用浏览器翻译。服务条款、隐私政策和退款政策也在后台编写，由站点直接提供页面，并在注册和下单时显示链接。

[套餐和下单](docs/plans.md) · [文章、公告和条款](docs/content.md)

## 从已有站点迁移

1. 备份数据库、原始 `.env`、持久化卷、插件和部署配置。保留原来的 `APP_KEY`，不要重新初始化站点。
2. 在隔离环境恢复备份，使用独立的数据库和 Redis。关闭真实收款和对外通知，测试节点只连接试迁环境。
3. 在新代码目录运行 `php artisan qboard:preflight`。如果提示节点已绑定或托管服务器仍启用，先在原面板完成独立对接，验证通过再解除绑定、停用托管服务器。检查不会删除历史数据。
4. 用同一批用户、订单和流量记录逐项对照下表。先演练一次回退，再安排正式切换。

| 验收项 | 通过条件 |
| --- | --- |
| 账号和套餐 | 原密码可以登录，余额、到期日、已用流量和权限组一致 |
| 订阅和节点 | 原订阅链接可用，节点列表和连接参数一致，测试节点能拉取用户和上报流量 |
| 订单和收款 | 历史订单金额与币种一致，在途订单能正确入账，重复通知不会重复开通 |
| 统计和任务 | 同一统计日的流量总量一致，跨日上报归属正确，重置任务只执行一次 |

切换时只让一套服务处理正式订单和流量上报。如果切换后已有新付款或新流量，回退前先保存并核对这部分记录，直接恢复旧备份会丢失新增数据。

在 1Panel 上部署的站点，可参考[挂载检查、试迁与回退](docs/1panel-migration.md)。生产环境建议固定试迁通过的镜像摘要。

## 许可

[MIT](LICENSE)
