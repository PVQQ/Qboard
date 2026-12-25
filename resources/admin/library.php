<?php

// The list and the form of articles. The components are in library.js and translation.js.
return [
    '{accessorKey:"category",header:({column:e})=>Q.jsx(eQt,{column:e,title:n("columns.category")}),cell:({row:e})=>Q.jsx(nKt,{variant:"secondary",className:"max-w-[180px] truncate",children:e.getValue("category")}),enableSorting:!0,size:1800}' =>
        '...BoardKnowledgeColumns(n)',
    // The toolbar was wider than a small window.
    'className:"flex flex-wrap items-center gap-2 sm:flex-nowrap",children:[Q.jsx(X2t,{refreshData:t})' =>
        'className:"flex flex-wrap items-center gap-2",children:[Q.jsx(X2t,{refreshData:t}),Q.jsx(BoardTranslationSettings,{onSaved:t})',
    // The sort order is saved for the whole list, so sorting needs the whole list in its own order.
    'gE.success("排序保存成功")}):o(!0)},_=NGt({data:a,columns:e4t(' =>
        'gE.success(boardText("排序保存成功","The order is saved.","Порядок сохранён."))}):(n([]),r([]),o(!0))},_=NGt({data:a,columns:e4t(',
    'show:uy()}),Y2t={id:null,language:"zh-CN",category:"",title:"",body:"",show:!1}' =>
        'show:uy(),translate:uy()}),Y2t={id:null,get language(){return boardOwnLanguage()},category:"",title:"",body:"",show:!1,translate:!0}',
    'r("form.description","发布或编辑知识库文章，支持多语言和 Markdown 格式。")' =>
        'boardText("用户可在使用文档中看到已显示的文章。","Members find the articles that are shown under Knowledge.","Пользователи видят включённые статьи в разделе документации.")',
    'Q.jsxs("div",{className:"grid gap-4 md:grid-cols-2",children:[Q.jsx($y,{control:a.control,name:"language"' =>
        'Q.jsxs("div",{className:"grid gap-4 md:grid-cols-3",children:[Q.jsx($y,{control:a.control,name:"translate",render:({field:e})=>Q.jsx(BoardTranslateSwitch,{value:e.value,onChange:e.onChange})}),Q.jsx($y,{control:a.control,name:"language"',
    'children:r("form.language")' => 'children:boardText("原文语言","Written in","Язык статьи")',
    '{value:"ru-RU"}].map(e=>Q.jsx(Lzt,{value:e.value,className:"cursor-pointer font-mono text-xs",children:r(`languages.${e.value}`)},e.value))' =>
        '{value:"ru-RU"},{value:"fa-IR"}].map(e=>Q.jsx(Lzt,{value:e.value,className:"cursor-pointer font-mono text-xs",children:boardLanguages[e.value]},e.value))',
];
