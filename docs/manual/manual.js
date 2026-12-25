'use strict';
const contents = document.querySelector('#contents');
const field = document.querySelector('#find');
const results = document.querySelector('#results');

function search() {
  const query = field.value.trim().toLowerCase();
  results.replaceChildren();
  results.hidden = !query;
  contents.hidden = !!query;
  if (!query) return;
  const hits = manual.map(([href, heading, chapter, text]) => {
    const name = heading.toLowerCase();
    const at = text.toLowerCase().indexOf(query);
    return {href, heading, chapter, text, at, score: name === query ? 3 : name.includes(query) ? 2 : at >= 0 ? 1 : 0};
  }).filter(hit => hit.score).sort((a, b) => b.score - a.score);
  for (const {href, heading, chapter, text, at} of hits.slice(0, 30)) {
    const link = document.createElement('a');
    link.href = './' + href;
    link.textContent = heading;
    const note = document.createElement('small');
    const start = Math.max(0, at - 12);
    note.textContent = [chapter, text.slice(start, start + query.length + 36)].filter(Boolean).join('：');
    link.append(note);
    link.addEventListener('click', () => { field.value = ''; search(); });
    results.append(link);
  }
  if (!results.childElementCount) results.textContent = '没有找到。换个词试试，例如“退款”或“倍率”。';
}
field.addEventListener('input', search);
field.addEventListener('keydown', event => {
  if (event.key === 'Enter') results.querySelector('a')?.click();
  if (event.key === 'Escape') { field.value = ''; search(); field.blur(); }
});
document.addEventListener('keydown', event => {
  if (event.key !== '/' || event.ctrlKey || event.metaKey || event.altKey || document.activeElement === field) return;
  event.preventDefault();
  field.focus();
});

const current = contents.querySelector('[aria-current]');
if (current && matchMedia('(max-width:760px)').matches) contents.scrollLeft = current.offsetLeft - 24;
else if (current) contents.parentElement.scrollTop = current.offsetTop - contents.parentElement.clientHeight / 2;

for (const block of document.querySelectorAll('pre')) {
  const button = document.createElement('button');
  button.type = 'button';
  button.textContent = '复制';
  button.addEventListener('click', async () => {
    const code = block.querySelector('code');
    try {
      await navigator.clipboard.writeText(code.textContent);
      button.textContent = '已复制';
    } catch {
      getSelection().selectAllChildren(code);
      button.textContent = '请手动复制';
    }
    setTimeout(() => { button.textContent = '复制'; }, 1700);
  });
  block.append(button);
}
