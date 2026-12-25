# 手册的生成和发布

在线阅读：<https://pvqq.github.io/Qboard/>

手册的正文就是 `docs/` 里的 Markdown 文件，图片在 `docs/images/`。修改它们并合并到 `main` 后，`.github/workflows/manual.yml` 会检查链接并自动发布。首次发布前，在仓库的 Settings → Pages 把 Source 设为 GitHub Actions，否则发布这一步会失败。

## 在本机预览

需要 Python 3.10 或更新版本。

```bash
python3 -m pip install 'markdown-it-py==4.3.0'
python3 -B docs/manual/build.py public_manual
python3 -B docs/manual/check.py public_manual
```

直接打开 `public_manual/index.html` 即可，不需要启动服务。

## 增加一章

1. 在 `docs/` 新建 Markdown 文件，第一行是一级标题。
2. 在 `build.py` 的 `GROUPS` 中加入文件名。
3. 图片存为有损 WebP，放进 `docs/images/`。单独成段的图片会显示说明文字，内容取自替代文本。

截图请使用演示数据，不要出现真实的域名、邮箱、订阅链接或密钥。
