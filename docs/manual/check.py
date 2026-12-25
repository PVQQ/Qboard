"""Find dead links, repeated anchors and Markdown that was not rendered: python3 docs/manual/check.py public_manual"""
import re
import sys
from html.parser import HTMLParser
from pathlib import Path
from urllib.parse import unquote, urlsplit

ROOT = Path(sys.argv[1])
DOCS = Path(__file__).resolve().parent.parent


class Page(HTMLParser):
    def __init__(self, file):
        super().__init__()
        self.ids, self.urls, self.open, self.titles, self.words = set(), [], [], 0, ''
        self.feed(file.read_text(encoding='utf-8'))
        self.close()
        assert not self.open, (file.name, self.open)

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if tag not in {'br', 'hr', 'img', 'input', 'link', 'meta'}:
            self.open.append(tag)
        if 'id' in attrs:
            assert attrs['id'] not in self.ids, attrs['id']
            self.ids.add(attrs['id'])
        self.titles += tag == 'h1'
        self.urls += [attrs[name] for name in ('href', 'src') if name in attrs]
        assert tag != 'img' or 'alt' in attrs, attrs

    def handle_endtag(self, tag):
        assert self.open and self.open.pop() == tag, (tag, self.getpos())

    def handle_data(self, text):
        if not {'code', 'script'} & set(self.open):
            self.words += text


pages = {file.name: Page(file) for file in ROOT.glob('*.html')}
links = 0
for name, page in pages.items():
    assert page.titles == 1, name
    assert not re.search(r'\*\*|\]\(|\{\{|^\s*\|', page.words, re.M), (name, re.search(r'.*(\*\*|\]\(|\{\{|^\s*\|).*', page.words, re.M)[0])
    for url in map(urlsplit, page.urls):
        links += 1
        if url.scheme:
            assert url.scheme in ('https', 'data'), (name, url)
            continue
        target = name if not url.path else 'index.html' if url.path == './' else url.path.removeprefix('./')
        assert (ROOT / target).is_file(), (name, target)
        assert not url.fragment or unquote(url.fragment) in pages[target].ids, (name, target, url.fragment)
# Every guide belongs in the manual, and every picture in a guide or in the README.
missing = {file.stem for file in DOCS.glob('*.md')} - {name.removesuffix('.html') for name in pages}
assert not missing, missing
texts = ''.join(file.read_text(encoding='utf-8') for file in [*DOCS.glob('*.md'), DOCS.parent / 'README.md'])
unused = {file.name for file in (DOCS / 'images').iterdir()} - set(re.findall(r'images/([\w.-]+)', texts))
assert not unused, unused
# Links of the pages that are read on GitHub only
for file in (DOCS.parent / 'README.md', DOCS / 'manual/README.md'):
    text = re.sub(r'```.*?```', '', file.read_text(encoding='utf-8'), flags=re.S)
    for url in re.findall(r'\]\(([^)\s]+)\)|src="([^"]+)"', text):
        path = urlsplit(''.join(url))
        assert path.scheme or not path.path or (file.parent / unquote(path.path)).exists(), (file.name, path.path)
print(f'{len(pages)} pages, {links} links and all anchors OK')
