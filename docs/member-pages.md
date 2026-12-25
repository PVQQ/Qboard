# 套餐、下单和文档页面

用户端主题来自编译后的 `theme/Xboard/assets/umi.js`，上游不提供源代码。套餐列表、下单和使用文档三个页面由 `resources/theme/` 中的源代码替换：

| 文件 | 内容 |
| --- | --- |
| `pages.js` | 三个页面的代码 |
| `pages.css` | 样式，沿用主题色和深色模式 |
| `messages.json` | 八种语言的文字 |
| `icons.json` | 菜单图标（Material Design Icons，Apache 2.0），不再从外部服务器加载 |

`App\Support\ThemePages` 在发布主题时把它们写入 `public/theme/Xboard/assets/umi-traffic.js`。修改后运行 `php artisan xboard:update`，或在后台重新保存主题。

`pages.js` 开头的 `board` 列出了它使用的编译代码中的名称。更换 `umi.js` 后这些名称会变，因此 `ThemePages::BUNDLE` 记录了文件的 SHA-256。两者不符时，主题会使用自带的页面，并在日志中留下提示。

## 填写建议

- 套餐页面直接显示流量、限速、设备数和标签，套餐描述里不必再写一遍。
- 某个付款周期比按月付款便宜时，页面会自动显示节省的百分比，按月付价格计算。
- 文档分类或标题里写上 Windows、macOS、iOS、Android 或 Linux，对应设备的用户会先看到这些文档。
- 每种语言各写一篇文章。后台列表的「复制」按钮可以从现有文章开始翻译，副本默认隐藏。用户的语言没有任何文章时，会显示另一种语言的文章。

## 检查

`tests/Browser/check-pages.cjs` 在 Chrome 中检查价格、优惠码、下单、搜索和后台列表。
