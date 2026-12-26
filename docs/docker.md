# Docker 快速安装

仅适用于全新站点。已有数据请看 [从 Xboard 升级](xboard-upgrade.md)。

需要 Git、Docker Engine 和 Docker Compose v2。以下示例使用 SQLite 和容器内的 Redis。默认只在宿主机回环地址提供 HTTP，公网访问请配置 HTTPS 反向代理。

## 安装

在没有同名目录的位置执行。先创建空文件，避免 Docker 将 `.env` 创建成目录。

```bash
git clone --depth 1 https://github.com/PVQQ/Qboard.git Qboard &&
cd Qboard &&
cp compose.sample.yaml compose.yaml &&
touch .env &&
mkdir -p .docker/.data storage/logs storage/theme plugins &&
docker compose config --quiet &&
docker compose pull xboard
```

在同一目录运行安装命令，按提示输入自己的管理员邮箱。保存终端显示的管理入口和随机密码。若没有看到安装成功提示，请先排查错误，不要重复初始化。

```bash
docker compose run --rm -e ENABLE_SQLITE=true -e ENABLE_REDIS=true xboard php artisan xboard:install
```

确认安装标记后启动站点。

```bash
grep -Eq '^INSTALLED=(1|true)$' .env &&
docker compose up -d xboard
docker compose ps
docker compose logs --tail=80 xboard
curl -I http://127.0.0.1:7001/
```

将宿主机上的反向代理指向 `http://127.0.0.1:7001`。反代也在容器中时，请使用共享网络和服务名，参阅 [1Panel 配置](../compose.1panel.sample.yaml)。首次登录后修改管理员密码，填写站点 HTTPS 地址，配置邮件、币种、节点和套餐。依赖 WebSocket 的节点需要启用 `ENABLE_WS_SERVER=true` 并转发 `/ws`。

## 数据与更新

- 镜像为 `ghcr.io/pvqq/qboard:latest`。[构建记录](https://github.com/PVQQ/Qboard/actions/workflows/docker-publish.yml)包含两个平台的匿名拉取、安装和升级结果。也可以[手动复测正式版](https://github.com/PVQQ/Qboard/actions/workflows/public-image.yml)。建议把已验证的镜像摘要记录在 `compose.yaml` 中。
- 备份 `.env`、`.docker/.data`（默认 SQLite 和媒体）、插件、主题、上传文件、Redis 卷和实际使用的编排。备份放到站点目录外并限制访问。
- 更新前先备份，在副本中验证，如使用固定摘要请先改成新摘要。停写后执行 `docker compose pull xboard && docker compose up -d --no-deps --force-recreate xboard`。检查启动日志和 `docker compose exec -T xboard php artisan migrate:status`。
- 失败时停掉新实例，按[回退步骤](xboard-upgrade.md#验收与回退)恢复同一时间点的数据和镜像。保留原项目名和卷，避免启动空站。

## 选择镜像版本

| 标签 | 用途 |
| --- | --- |
| `latest` | GitHub 最新正式版。合并到主分支不会移动这个标签 |
| `v1.0.0` | 固定正式版，适合生产部署 |
| `main` | 主分支上通过镜像安装测试的开发版 |
| `sha-xxxxxxx` | 指定构建，替换为提交号的前七位 |

镜像同时提供 Linux AMD64 和 ARM64。发布正式版时，工作流直接使用已在两个平台验证的镜像，无需重新编译。长期部署建议在 `compose.yaml` 固定镜像摘要，另存配套数据库备份。

```yaml
services:
  xboard:
    image: ghcr.io/pvqq/qboard:v1.0.0
```

## 从源码构建镜像

如果无法访问 GHCR，在干净的 Qboard Git 检出目录中执行以下命令。构建过程需要访问 GitHub、Docker Hub、Alpine 和 Composer 软件源。请勿在已有站点目录构建，以免把运行数据带入构建上下文。

```bash
rev=$(git rev-parse HEAD) &&
docker build --build-arg SOURCE_REVISION="$rev" -t "qboard:$rev" .
```

将应用的 `image` 改为构建出的本地标签，跳过拉取步骤。不要把代码目录挂载到 `/www`。
