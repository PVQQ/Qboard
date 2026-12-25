// The visual editor of the admin panel. resources/admin/editor.js loads it when a form needs it.
import {CrepeBuilder} from '@milkdown/crepe/builder';
import {blockEdit} from '@milkdown/crepe/feature/block-edit';
import {cursor} from '@milkdown/crepe/feature/cursor';
import {imageBlock} from '@milkdown/crepe/feature/image-block';
import {linkTooltip} from '@milkdown/crepe/feature/link-tooltip';
import {listItem} from '@milkdown/crepe/feature/list-item';
import {placeholder} from '@milkdown/crepe/feature/placeholder';
import {table} from '@milkdown/crepe/feature/table';
import {topBar} from '@milkdown/crepe/feature/top-bar';
import {editorViewCtx, parserCtx} from '@milkdown/kit/core';
import {uploadConfig} from '@milkdown/kit/plugin/upload';
import {htmlSchema} from '@milkdown/kit/preset/commonmark';
import {remarkGFMPlugin} from '@milkdown/kit/preset/gfm';
import {DOMParser as DocumentParser} from '@milkdown/kit/prose/model';
import {Plugin, TextSelection} from '@milkdown/kit/prose/state';
import {Decoration, DecorationSet} from '@milkdown/kit/prose/view';
import {$prose, $view} from '@milkdown/kit/utils';
import DOMPurify from 'dompurify';
import {texts} from './texts.js';

const START = '<!--access start-->', END = '<!--access end-->';
const VARIABLE = /\{\{\w+\}\}/g;

/** Members see this HTML as it is. Here it is only shown, without its scripts and without leaving its frame. */
function preview(html) {
    return DOMPurify.sanitize(html, {ALLOW_UNKNOWN_PROTOCOLS:true, FORBID_TAGS:['style'], FORBID_ATTR:['id', 'class']});
}

const SPECIAL = 'script, style, iframe, object, embed, video, audio, canvas, svg, math, form, button, input, textarea, select, details, [colspan], [rowspan]';
// A cell of a Markdown table holds one line.
const SPECIAL_TABLE = SPECIAL + ', caption, br, p, div, ul, ol, pre, blockquote, table';
const PLAIN = 'h1, h2, h3, h4, h5, h6, p, br, hr, strong, b, em, i, del, s, code, pre, blockquote, ul, ol, li, a, img, table, thead, tbody, tr, th, td, span[data-type=html]';
const PLAIN_ATTRIBUTES = ['href', 'src', 'alt', 'title', 'start', 'data-type', 'data-value'];

/**
 * Turns HTML into headings, text, lists, links, pictures and tables that can be edited.
 * What has no equivalent, such as a button that runs a script, stays a block of HTML.
 * With `careful`, everything that would lose its look stays HTML too.
 */
function toDocument(html, schema, careful) {
    const page = new DOMParser().parseFromString('<body>' + html, 'text/html'), {body} = page;
    // A translation comes in one plain element.
    while (body.childElementCount === 1 && body.firstElementChild.matches('div:not([style], [class], [id])') && body.textContent.trim() === body.firstElementChild.textContent.trim()) {
        body.firstElementChild.replaceWith(...body.firstElementChild.childNodes);
    }
    const keep = node => {
        const mark = page.createElement('span');
        mark.dataset.type = 'html';
        // An empty line would end the HTML in Markdown.
        const source = node.outerHTML ?? '<!--' + node.data + '-->';
        mark.dataset.value = /^<(script|style)/.test(source) ? source.replace(/\n\s*\n/g, '\n') : source.replace(/\n([ \t]*)\n/g, '\n$1&#10;');
        // A block needs a paragraph of its own.
        const alone = node.parentNode === body || (node.matches && node.matches('div, p, pre, table, ul, ol, blockquote, form, details, iframe, video, script, style'));
        const place = alone ? page.createElement('p') : mark;
        if (alone) place.append(mark);
        node.replaceWith(place);
    };
    const all = selector => [...body.querySelectorAll(selector)].filter(element => body.contains(element));
    if (careful) {
        [...body.children].filter(element => [element, ...element.querySelectorAll('*')].some(part => !part.matches(PLAIN)
            || [...part.attributes].some(({name, value}) => !PLAIN_ATTRIBUTES.includes(name) && !/^language-/.test(value) && !(name === 'align' && part.matches('th, td'))))).forEach(keep);
    }
    // Only its first row has headings, and then only headings.
    all('table').filter(table => table.querySelector(SPECIAL_TABLE)
        || [...table.rows].some((row, index) => row.querySelector('th') && (index > 0 || row.querySelector('td')))).forEach(keep);
    all('*').forEach(element => {
        const runs = [...element.attributes].some(({name, value}) => name.startsWith('on') || /^\s*javascript:/i.test(value));
        if (body.contains(element) && (runs || element.matches(SPECIAL))) keep(element);
    });
    const comments = page.createTreeWalker(body, NodeFilter.SHOW_COMMENT), found = [];
    while (comments.nextNode()) found.push(comments.currentNode);
    found.forEach(keep);
    all('table').forEach(table => {
        // Markdown tables start with a row of headings.
        if (!table.rows[0]?.querySelector('th')) [...table.rows[0]?.cells ?? []].forEach(cell => {
            const heading = page.createElement('th');
            heading.append(...cell.childNodes);
            cell.replaceWith(heading);
        });
        table.querySelectorAll('[align]').forEach(cell => { cell.style.textAlign = cell.align; });
    });
    all('s, strike').forEach(element => {
        const text = page.createElement('del');
        text.append(...element.childNodes);
        element.replaceWith(text);
    });
    // HTML ends a block of code with a line break that is not part of the code.
    all('pre').forEach(block => {
        const language = block.querySelector('code[class^="language-"]')?.className.slice(9);
        if (language) block.dataset.language = language;
        block.textContent = block.textContent.replace(/\n$/, '');
    });
    return DocumentParser.fromSchema(schema).parse(body);
}

function htmlView(say) {
    return $view(htmlSchema.node, () => (node, view, getPos) => {
        const block = view.state.doc.resolve(getPos()).parent.childCount === 1;
        const dom = document.createElement(block ? 'div' : 'span');
        dom.contentEditable = 'false';
        let editing = false;

        const button = (label, run, hint) => {
            const element = document.createElement('button');
            Object.assign(element, {type:'button', textContent:label, onclick:run});
            if (hint) element.title = hint;
            return element;
        };
        const change = value => {
            const at = getPos(), {tr} = view.state;
            view.dispatch(value.trim() ? tr.setNodeMarkup(at, undefined, {value}) : tr.delete(at, at + node.nodeSize));
        };
        const makeEditable = () => {
            const from = view.state.doc.resolve(getPos()).before();
            const content = toDocument(node.attrs.value, view.state.schema).content;
            view.dispatch(view.state.tr.replaceWith(from, from + view.state.doc.nodeAt(from).nodeSize, content).scrollIntoView());
            view.focus();
        };
        const editCode = () => {
            const code = document.createElement('textarea'), actions = document.createElement('div');
            code.value = node.attrs.value;
            code.rows = Math.min(16, code.value.split('\n').length + 1);
            code.spellcheck = false;
            code.setAttribute('aria-label', say.html);
            actions.className = 'be-actions';
            actions.append(button(say.done, () => { editing = false; code.value === node.attrs.value ? show() : change(code.value); }),
                button(say.cancel, () => { editing = false; show(); }));
            editing = true;
            dom.replaceChildren(code, actions);
            code.focus();
        };
        function show() {
            const {value} = node.attrs, marker = value.replace(/\s+/g, ' ').trim();
            dom.className = 'be-html';
            if (marker === START || marker === END) {
                dom.classList.add('is-access');
                dom.textContent = marker === START ? say.accessStart : say.accessEnd;
                return;
            }
            const frame = document.createElement('div'), content = document.createElement('div');
            content.innerHTML = preview(value);
            // Its links and fields do nothing here.
            content.inert = true;
            frame.append(content);
            if (!block || !(frame.textContent.trim() || frame.querySelector('img, video, table, hr, input, textarea, select'))) {
                dom.classList.add('is-code');
                dom.textContent = marker;
                dom.title = say.html;
                if (block) dom.onclick = () => { if (!editing) editCode(); };
                return;
            }
            dom.onclick = null;
            const actions = document.createElement('div');
            actions.className = 'be-actions';
            actions.append(button(say.makeEditable, makeEditable, say.makeEditableHint), button(say.editCode, editCode));
            dom.replaceChildren(actions, frame);
        }
        show();
        return {
            dom,
            update(next) {
                if (next.type !== node.type) return false;
                const changed = next.attrs.value !== node.attrs.value;
                node = next;
                if (changed && !editing) show();
                return true;
            },
            stopEvent: event => editing || event.target.tagName === 'BUTTON',
            ignoreMutation: () => true,
        };
    });
}

/** Marks what only members with a subscription see, and the {{variables}} that are filled in for each member. */
const marks = $prose(() => new Plugin({props:{decorations({doc}) {
    const found = [];
    let members = false;
    doc.forEach((node, at) => {
        const value = node.childCount === 1 && node.firstChild.type.name === 'html' ? node.firstChild.attrs.value.trim() : '';
        if (value === START) members = true;
        if (members) found.push(Decoration.node(at, at + node.nodeSize, {class:'be-members'}));
        if (value === END) members = false;
    });
    doc.descendants((node, at) => {
        if (!node.isText) return;
        for (const match of node.text.matchAll(VARIABLE)) {
            found.push(Decoration.inline(at + match.index, at + match.index + match[0].length, {class:'be-variable'}));
        }
    });
    return DecorationSet.create(doc, found);
}}}));

/** Calls back shortly after a change, and at once when the focus leaves the editor, before a click on Save. */
function watch(send) {
    let timer = null;
    const flush = () => {
        if (timer === null) return;
        clearTimeout(timer);
        timer = null;
        send();
    };
    const plugin = $prose(() => new Plugin({
        props:{handleDOMEvents:{blur() { flush(); }}},
        view: () => ({
            update(view, before) {
                if (view.state.doc.eq(before.doc)) return;
                clearTimeout(timer);
                timer = setTimeout(flush, 150);
            },
            destroy: () => clearTimeout(timer),
        }),
    }));
    return {plugin, flush};
}

/** Screenshots from a phone are large and can hold the place where they were taken. A new file is small and holds neither. */
async function smaller(file) {
    if (file.type === 'image/gif') return file;
    const picture = await createImageBitmap(file), scale = Math.min(1, 1600 / Math.max(picture.width, picture.height));
    const canvas = document.createElement('canvas');
    canvas.width = Math.round(picture.width * scale);
    canvas.height = Math.round(picture.height * scale);
    canvas.getContext('2d').drawImage(picture, 0, 0, canvas.width, canvas.height);
    const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/webp', 0.88));
    return new File([blob], 'picture.' + blob.type.split('/')[1], {type:blob.type});
}

/**
 * @param {HTMLElement} root
 * @param {{value:string, language:string, label:string, render:(markdown:string) => string,
 *     upload:(file:File) => Promise<string>, fail:(message:string) => void, onChange:(markdown:string) => void}} options
 */
export async function createEditor(root, {value, language, label, render, upload, fail, onChange}) {
    const say = texts(language);
    const send = async file => {
        // Without the smaller copy, the picture could still hold the place where it was taken.
        const picture = await smaller(file).catch(error => { fail(say.badPicture); throw error; });
        const address = await upload(picture);
        if (!address) throw new Error('The picture was not saved.');
        return address;
    };
    const crepe = new CrepeBuilder({root, defaultValue:value, preserveSource:true, tabIndent:false, ariaLabel:label, locale:say, exclude:['Footnote']});
    crepe.addFeature(listItem).addFeature(linkTooltip).addFeature(table).addFeature(cursor)
        .addFeature(imageBlock, {onUpload:send, resizable:false})
        .addFeature(placeholder, {text:say.start, mode:'doc'})
        // Member pages have no task lists.
        .addFeature(blockEdit, {textGroup:{h5:null, h6:null}, listGroup:{taskList:null}})
        .addFeature(topBar, {buildTopBar(builder) {
            const {group} = builder.getGroup('list');
            group.items = group.items.filter(item => item.key !== 'task-list');
        }});
    let ready = false;
    // In the name of a variable, "_" must stay as it is.
    const read = () => crepe.getMarkdown().replace(/\{\{[\w\\]+\}\}/g, name => name.replace(/\\/g, ''));
    const {plugin, flush} = watch(() => ready && onChange(read()));
    crepe.editor.use(htmlView(say)).use(marks).use(plugin).config(ctx => {
        ctx.update(uploadConfig.key, options => ({
            ...options,
            // A picture that is pasted into an empty paragraph goes above it, so that no empty line stays before it.
            getInsertPos(event, ctx, at) {
                const {$from} = ctx.get(editorViewCtx).state.selection;
                return event.type === 'paste' && $from.depth && !$from.parent.childCount ? $from.before() : at;
            },
        }));
        // As in the member theme, one tilde is only a tilde: 5~10 GB, 100~200 GB.
        ctx.set(remarkGFMPlugin.options.key, {singleTilde:false});
    });
    const editor = await crepe.create();
    ready = true;

    const act = run => editor.action(ctx => { run(ctx.get(editorViewCtx), ctx); ctx.get(editorViewCtx).focus(); });
    return {
        flush,
        destroy: () => crepe.destroy(),
        insertText: text => act(view => view.dispatch(view.state.tr.insertText(text).scrollIntoView())),
        /** Puts the selected blocks, or a new paragraph, between the two markers. */
        insertMembersOnly: () => act((view, ctx) => {
            const {doc, selection:{$from, $to}, schema} = view.state;
            const from = $from.before(1), to = $to.after(1), marker = text => ctx.get(parserCtx)(text).firstChild;
            const chosen = doc.slice(from, to).content;
            const blocks = chosen.textBetween(0, chosen.size).trim() ? chosen : schema.nodes.paragraph.create(null, schema.text(say.accessText));
            const {tr} = view.state;
            tr.replaceWith(from, to, [marker(START)]).insert(from + marker(START).nodeSize, blocks);
            tr.insert(tr.mapping.map(to), marker(END));
            view.dispatch(tr.setSelection(TextSelection.near(tr.doc.resolve(from + marker(START).nodeSize + 1))).scrollIntoView());
        }),
        /** Whether there is HTML that makeEditable could turn into text. */
        hasHtml() {
            let found = false;
            editor.action(ctx => ctx.get(editorViewCtx).state.doc.descendants(node => {
                found ||= node.type.name === 'html' && !/^\s*(<!--|<br\s*\/?>)/.test(node.attrs.value);
            }));
            return found;
        },
        makeEditable: careful => act(view => {
            const {tr, doc, schema} = view.state;
            view.dispatch(tr.replaceWith(0, doc.content.size, toDocument(render(crepe.getMarkdown()), schema, careful).content));
        }),
    };
}
