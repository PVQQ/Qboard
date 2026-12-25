// The texts of the editor. A key with a dot belongs to Milkdown, which has its own English texts.
const english = {
    start:'Write here. Type / for headings, lists, pictures and tables.',
    html:'HTML code', editCode:'Edit code', done:'Done', cancel:'Cancel', makeEditable:'Turn into text',
    makeEditableHint:'Makes this part editable like the rest. Text, links, pictures and tables stay. Colors and layout are lost.',
    accessStart:'Only members with a subscription see this part', accessEnd:'End of the part for members with a subscription',
    accessText:'Write what only members with a subscription see.',
    badPicture:'This picture could not be read. Use PNG, JPEG, WebP or GIF.',
};
const others = {
    zh: {
        start:'在此输入。输入 / 可插入标题、列表、图片和表格。',
        html:'HTML 代码', editCode:'编辑代码', done:'完成', cancel:'取消', makeEditable:'转为文本',
        makeEditableHint:'转换后可直接编辑。文字、链接、图片和表格会保留，颜色和布局会丢失。',
        accessStart:'以下内容仅有效订阅用户可见', accessEnd:'仅有效订阅用户可见的内容到此为止',
        accessText:'在此填写仅有效订阅用户可见的内容。', badPicture:'无法读取该图片，请使用 PNG、JPEG、WebP 或 GIF 格式。',
        'common.confirm':'确定', 'format.bold':'加粗', 'format.italic':'斜体', 'format.strikethrough':'删除线', 'format.inlineCode':'行内代码', 'format.link':'链接',
        'block.paragraph':'正文', 'block.heading1':'一级标题', 'block.heading2':'二级标题', 'block.heading3':'三级标题', 'block.heading4':'四级标题',
        'block.heading5':'五级标题', 'block.heading6':'六级标题', 'block.quote':'引用', 'block.divider':'分隔线', 'block.bulletList':'无序列表',
        'block.orderedList':'有序列表', 'block.image':'图片', 'block.table':'表格', 'block.codeBlock':'代码块',
        'slashMenu.textGroup':'文本', 'slashMenu.listGroup':'列表', 'slashMenu.advancedGroup':'插入', 'slashMenu.text':'正文',
        'slashMenu.bulletList':'无序列表', 'slashMenu.orderedList':'有序列表', 'slashMenu.codeBlock':'代码块',
        'blockHandle.add':'添加内容', 'link.placeholder':'粘贴链接…', 'link.copy':'复制链接', 'link.edit':'编辑链接', 'link.remove':'移除链接',
        'image.upload':'上传', 'image.uploadFile':'上传图片', 'image.pasteLink':'或粘贴图片链接', 'image.caption':'图片说明',
        'table.addRow':'添加行', 'table.addColumn':'添加列', 'table.deleteRow':'删除行', 'table.deleteColumn':'删除列',
        'table.alignLeft':'左对齐', 'table.alignCenter':'居中', 'table.alignRight':'右对齐',
    },
    ru: {
        start:'Пишите здесь. Введите /, чтобы вставить заголовок, список, картинку или таблицу.',
        html:'HTML-код', editCode:'Изменить код', done:'Готово', cancel:'Отмена', makeEditable:'Превратить в текст',
        makeEditableHint:'Эту часть можно будет править как обычный текст. Текст, ссылки, картинки и таблицы останутся, цвета и вёрстка пропадут.',
        accessStart:'Эту часть видят только пользователи с подпиской', accessEnd:'Конец части для пользователей с подпиской',
        accessText:'Напишите то, что увидят только пользователи с подпиской.', badPicture:'Не удалось прочитать изображение. Подойдут PNG, JPEG, WebP и GIF.',
        'common.confirm':'ОК', 'format.bold':'Жирный', 'format.italic':'Курсив', 'format.strikethrough':'Зачёркнутый', 'format.inlineCode':'Код', 'format.link':'Ссылка',
        'block.paragraph':'Текст', 'block.heading1':'Заголовок 1', 'block.heading2':'Заголовок 2', 'block.heading3':'Заголовок 3', 'block.heading4':'Заголовок 4',
        'block.heading5':'Заголовок 5', 'block.heading6':'Заголовок 6', 'block.quote':'Цитата', 'block.divider':'Разделитель', 'block.bulletList':'Маркированный список',
        'block.orderedList':'Нумерованный список', 'block.image':'Картинка', 'block.table':'Таблица', 'block.codeBlock':'Блок кода',
        'slashMenu.textGroup':'Текст', 'slashMenu.listGroup':'Списки', 'slashMenu.advancedGroup':'Вставить', 'slashMenu.text':'Текст',
        'slashMenu.bulletList':'Маркированный список', 'slashMenu.orderedList':'Нумерованный список', 'slashMenu.codeBlock':'Блок кода',
        'blockHandle.add':'Добавить блок', 'link.placeholder':'Вставьте ссылку…', 'link.copy':'Копировать ссылку', 'link.edit':'Изменить ссылку', 'link.remove':'Убрать ссылку',
        'image.upload':'Загрузить', 'image.uploadFile':'Загрузить картинку', 'image.pasteLink':'или вставьте ссылку', 'image.caption':'Описание картинки',
        'table.addRow':'Добавить строку', 'table.addColumn':'Добавить столбец', 'table.deleteRow':'Удалить строку', 'table.deleteColumn':'Удалить столбец',
        'table.alignLeft':'По левому краю', 'table.alignCenter':'По центру', 'table.alignRight':'По правому краю',
    },
};

export function texts(language) {
    return {...english, ...others[String(language).slice(0, 2)]};
}
