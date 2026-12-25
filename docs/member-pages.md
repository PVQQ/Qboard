# 用户端页面的代码

怎样设置套餐和价格，请看[套餐和下单](plans.md)。本页面向修改代码的人。

用户端主题来自编译后的 `theme/Xboard/assets/umi.js`，上游不提供源代码。套餐列表、下单和使用文档三个页面由 `resources/theme/` 中的源代码替换：

| 文件 | 内容 |
| --- | --- |
| `pages.js` | 三个页面的代码 |
| `pages.css` | 样式，沿用主题色和深色模式 |
| `messages.json` | 八种语言的文字 |
| `pages.es2015.js` | 由 `pages.js` 生成，供旧浏览器使用，不要直接修改 |
| `icons.json` | 菜单图标（Material Design Icons，Apache 2.0），不再从外部服务器加载 |

`App\Support\ThemePages` 在发布主题时把它们写入 `public/theme/Xboard/assets/umi-traffic.js`。修改 `pages.js` 后，先在 `resources/editor` 中运行 `npm ci && npm run build`，再运行 `php artisan xboard:update`，或在后台重新保存主题。

`pages.js` 开头的 `board` 列出了它使用的编译代码中的名称。更换 `umi.js` 后这些名称会变，因此 `ThemePages::BUNDLE` 记录了文件的 SHA-256。两者不符时，主题会使用自带的页面，并在日志中留下提示。

## 填写建议

- 套餐页面直接显示流量、限速、设备数和标签，套餐描述里不必再写一遍。
- 某个付款周期比按月付款便宜时，页面会自动显示节省的百分比，按月付价格计算。
- 下单页的总计由服务器按正式下单的步骤计算，包括优惠码、会员折扣、当前套餐折抵和余额。支付方式的手续费在下一页计入。
- 文档分类或标题里写上 Windows、macOS、iOS、Android 或 Linux，对应设备的用户会先看到这些文档。
- 文章只需写一篇，使用其他语言的用户可以用浏览器翻译，见[文章、公告和条款](content.md)。

## 检查

`tests/Browser/check-pages.cjs` 在 Chrome 中检查价格、优惠码、下单、注册、搜索、浏览器翻译和后台列表。`check-editor.cjs` 检查编辑页面。
