"""Build the manual for GitHub Pages from the Markdown files in docs/: python3 docs/manual/build.py public_manual"""
import html
import json
import os
import re
import shutil
import sys
from pathlib import Path
from urllib.parse import quote

from markdown_it import MarkdownIt

HERE = Path(__file__).resolve().parent
DOCS = HERE.parent
ROOT = DOCS.parent
OUT = Path(sys.argv[1]) if len(sys.argv) > 1 else ROOT / 'public_manual'
REPO = 'https://github.com/PVQQ/Qboard'

GROUPS = {
    '安装与升级': ['docker', 'xboard-upgrade', '1panel-migration'],
    '开站': ['first-steps', 'plans', 'content'],
    '收款': ['admin-currency', 'stripe', 'payments'],
    '节点与流量': ['nodes', 'traffic-detail', 'traffic-calendar'],
    '通知与维护': ['telegram', 'maintenance'],
    '开发': ['member-pages'],
}
ORDER = [slug for slugs in GROUPS.values() for slug in slugs]
# Short names for the menu. The other chapters use their heading.
MENU = {
    '1panel-migration': '1Panel 迁移',
    'xboard-upgrade': '从 Xboard 升级',
    'admin-currency': '站点币种',
    'stripe': 'Stripe 收款',
    'traffic-detail': '流量明细',
}
COMMON = [
    ('docker', '全新安装', '在新服务器上用 Docker 安装，几条命令即可启动。'),
    ('xboard-upgrade', '从 Xboard 升级', '保留用户、订单和订阅链接，先试迁再切换。'),
    ('first-steps', '开站设置', '从站点信息到第一笔测试订单，按顺序完成。'),
    ('maintenance', '维护与排错', '备份、常用命令，以及付款、节点和邮件的常见问题。'),
]
SHOWN = [
    ('plans', 'plans', '套餐页'),
    ('checkout', 'plans', '下单页'),
    ('admin-guide', 'content', '可视化编辑器'),
    ('admin-traffic', 'traffic-detail', '节点流量明细'),
]
esc = html.escape
markdown = MarkdownIt('commonmark', {'html': False}).enable(['table', 'strikethrough'])


def anchor(text, taken):
    """The anchor that GitHub gives a heading, so that links work in both places."""
    base = re.sub(r'[^\w\- ]', '', text.strip().lower()).replace(' ', '-')
    name, count = base, 0
    while name in taken:
        count += 1
        name = f'{base}-{count}'
    taken.add(name)
    return name


def size(image):
    """Width and height of a lossy WebP file, so that the page does not jump while pictures load."""
    data = image.read_bytes()[:30]
    if data[:4] + data[8:16] != b'RIFFWEBPVP8 ':
        raise SystemExit(f'{image.name}: save it as a lossy WebP file')
    return [int.from_bytes(data[at:at + 2], 'little') & 0x3FFF for at in (26, 28)]


def link(url):
    """Chapters link to each other. Everything else in the repository opens on GitHub."""
    if re.match(r'https?://|#', url):
        return url
    path, _, fragment = url.partition('#')
    target = (DOCS / path).resolve()
    if not target.exists():
        raise SystemExit(f'Missing file: {url}')
    fragment = '#' + fragment if fragment else ''
    if target.parent == DOCS and target.stem in ORDER and target.suffix == '.md':
        return f'./{target.stem}.html{fragment}'
    return f'{REPO}/blob/main/{quote(str(target.relative_to(ROOT)))}{fragment}'


def picture(source, text):
    name = Path(source).name
    width, height = size(DOCS / 'images' / name)
    return (f'<figure{" class=narrow" if width < 1400 else ""}><a href="./images/{name}">'
            f'<img src="./images/{name}" width="{width}" height="{height}" loading="lazy" alt="{esc(text)}"></a>'
            f'<figcaption>{esc(text)}</figcaption></figure>')


def plain(tokens):
    return ''.join(t.content if t.type in ('text', 'code_inline') else ' ' if t.type == 'softbreak' else plain(t.children or [])
                   for t in tokens)


def chapter(slug):
    """Returns title, body, second level headings and [anchor, heading, text] of each section."""
    tokens = markdown.parse((DOCS / f'{slug}.md').read_text(encoding='utf-8'))
    title, headings, taken = '', [], set()
    sections = [['', '', []]]
    for index, token in enumerate(tokens):
        if token.type == 'heading_open':
            text = plain(tokens[index + 1].children)
            name = anchor(text, taken)
            if token.tag == 'h1':
                title = text
                continue
            token.attrSet('id', name)
            sections.append([name, text, []])
            if token.tag == 'h2':
                headings.append((name, text))
        elif token.type == 'inline':
            for child in token.children:
                if child.type == 'link_open':
                    child.attrSet('href', link(child.attrGet('href')))
            if tokens[index - 1].type != 'heading_open':
                sections[-1][2].append(plain(token.children))
        elif token.type == 'fence':
            sections[-1][2].append(token.content)
    assert tokens[0].tag == 'h1' and title, slug
    body = markdown.renderer.render(tokens[3:], markdown.options, {})
    body = re.sub(r'<p><img src="([^"]+)" alt="([^"]*)" ?/?></p>', lambda m: picture(m[1], html.unescape(m[2])), body)
    body = re.sub(r'<pre><code class="language-(\w+)">', lambda m: f'<pre data-lang="{m[1].upper()}"><code>', body)
    body = body.replace('<pre><code>', '<pre data-lang="TEXT"><code>').replace('<br />', '<br>')
    body = re.sub(r'<table>.*?</table>', r'<div class="table">\g<0></div>', body, flags=re.S)
    return title, body, headings, sections


def page(slug, title, content):
    nav = f'<a href="./"{" aria-current=page" if slug == "index" else ""}>手册首页</a>'
    for group, slugs in GROUPS.items():
        nav += f'<b>{group}</b>'
        for item in slugs:
            nav += f'<a href="./{item}.html"{" aria-current=page" if item == slug else ""}>{menu(item)}</a>'
    source = f'<a href="{REPO}/blob/main/docs/{slug}.md">本页源文件</a>' if slug != 'index' else ''
    text = (HERE / 'page.html').read_text(encoding='utf-8')
    for key, value in {'TITLE': esc(title) + ' · ' if title else '', 'NAV': nav, 'CONTENT': content, 'SOURCE': source, 'REPO': REPO}.items():
        text = text.replace('{{' + key + '}}', value)
    # Keep the search index in sync with the published HTML across Pages caches.
    revision = os.environ.get('GITHUB_SHA')
    if revision:
        text = text.replace('src="./search.js"', f'src="./search.js?v={quote(revision)}"')
    (OUT / f'{slug}.html').write_text(text, encoding='utf-8')


def menu(slug):
    return esc(MENU.get(slug, chapters[slug][0]))


def home():
    cards = ''.join(f'<a href="./{slug}.html"><strong>{title}</strong><span>{text}</span></a>' for slug, title, text in COMMON)
    shots = ''
    for name, slug, title in SHOWN:
        width, height = size(DOCS / 'images' / f'{name}.webp')
        shots += (f'<a href="./{slug}.html"><img src="./images/{name}.webp" width="{width}" height="{height}" loading="lazy" alt="">'
                  f'<span>{title}</span></a>')
    index = ''.join(f'<div><b>{group}</b>' + ''.join(f'<a href="./{slug}.html">{menu(slug)}</a>' for slug in slugs) + '</div>'
                    for group, slugs in GROUPS.items())
    return ((HERE / 'hero.html').read_text(encoding='utf-8')
            + f'<section class="home"><h2>常用操作</h2><div class="cards">{cards}</div>'
            + f'<h2>界面</h2><div class="shots">{shots}</div>'
            + f'<h2>章节目录</h2><nav class="sitemap" aria-label="章节目录">{index}</nav></section>')


OUT.mkdir(parents=True, exist_ok=True)
chapters = {slug: chapter(slug) for slug in ORDER}
search = []
for position, slug in enumerate(ORDER):
    title, body, headings, sections = chapters[slug]
    group = next(name for name, slugs in GROUPS.items() if slug in slugs)
    jump = ''.join(f'<a href="#{name}">{esc(text)}</a>' for name, text in headings)
    before = ORDER[position - 1] if position else None
    after = ORDER[position + 1] if position + 1 < len(ORDER) else None
    content = (f'<article><p class="chapter">{group}</p><h1>{esc(title)}</h1>'
               + (f'<nav class="jump" aria-label="本页内容">{jump}</nav>' if len(headings) > 2 else '') + body + '</article>'
               + '<nav class="next" aria-label="前后章节">'
               + (f'<a href="./{before}.html">← {menu(before)}</a>' if before else '<a href="./">← 手册首页</a>')
               + (f'<a href="./{after}.html">{menu(after)} →</a>' if after else '<a href="./">手册首页 →</a>') + '</nav>')
    page(slug, title, content)
    for name, heading, texts in sections:
        text = ' '.join(' '.join(texts).split())
        # The first section indexes the chapter title even when there is no introduction.
        search.append([f'{slug}.html' + (f'#{name}' if name else ''), heading or title, title if heading else '', text])
assert {row[0] for row in search if '#' not in row[0]} == {f'{slug}.html' for slug in ORDER}
page('index', '', home())
(OUT / 'search.js').write_text('const manual = ' + json.dumps(search, ensure_ascii=False, separators=(',', ':')).replace('<', r'\u003c')
                               + ';\n', encoding='utf-8')
for name in ('manual.css', 'manual.js'):
    shutil.copyfile(HERE / name, OUT / name)
used = set(re.findall(r'\./images/([\w-]+\.webp)', ''.join(p.read_text(encoding='utf-8') for p in OUT.glob('*.html'))))
(OUT / 'images').mkdir(exist_ok=True)
for name in used:
    shutil.copyfile(DOCS / 'images' / name, OUT / 'images' / name)
print(f'Built {len(ORDER)} chapters, {len(search)} search entries, {len(used)} pictures')
