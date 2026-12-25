<?php

// The article list. BoardKnowledgeColumns and the other components are in library.js.
return [
    // The toolbar was wider than a small window.
    'className:"flex flex-wrap items-center gap-2 sm:flex-nowrap",children:[Q.jsx(X2t,{refreshData:t})' =>
        'className:"flex flex-wrap items-center gap-2",children:[Q.jsx(X2t,{refreshData:t})',
    // The sort order is saved for the whole list, so sorting needs the whole list in its own order.
    'gE.success("排序保存成功")}):o(!0)},_=NGt({data:a,columns:e4t(' =>
        'gE.success(boardText("排序保存成功","Order saved","Порядок сохранён"))}):(n([]),r([]),o(!0))},_=NGt({data:a,columns:e4t(',
    // The language tells translations of an article apart.
    '{accessorKey:"category",header:({column:e})=>Q.jsx(eQt,{column:e,title:n("columns.category")}),cell:({row:e})=>Q.jsx(nKt,{variant:"secondary",className:"max-w-[180px] truncate",children:e.getValue("category")}),enableSorting:!0,size:1800}' =>
        '...BoardKnowledgeColumns(n)',
    's("columns.category"),options:Array.from(new Set(e.getCoreRowModel().rows.map(e=>e.getValue("category")))).map(e=>({label:e,value:e}))}),r&&Q.jsxs(' =>
        's("columns.category"),options:Array.from(new Set(e.getCoreRowModel().rows.map(e=>e.getValue("category")))).map(e=>({label:e,value:e}))}),Q.jsx(Q2t,{column:e.getColumn("language"),title:s("form.language"),options:BoardLanguages(e,s)}),r&&Q.jsxs(',
    // A copy is the quickest start for a translation. It stays hidden until it is ready.
    's&&i.id&&ND(i.id).then(({data:e})=>{a.reset(e)})' =>
        's&&(i.id||i.copyOf)&&ND(i.id||i.copyOf).then(({data:e})=>{a.reset(i.copyOf?{...e,id:null,show:!1}:e)})',
    'children:n("form.edit")})]}),type:"edit",defaultFormValues:t.original}),Q.jsx(hQt,{title:n("messages.deleteConfirm"),description:n("messages.deleteDescription"),confirmText:n("messages.deleteButton"),variant:"destructive",onConfirm:async()=>{LD(' =>
        'children:n("form.edit")})]}),type:"edit",defaultFormValues:t.original}),Q.jsx(BoardCopyArticle,{article:t.original,refreshData:e}),Q.jsx(hQt,{title:n("messages.deleteConfirm"),description:n("messages.deleteDescription"),confirmText:n("messages.deleteButton"),variant:"destructive",onConfirm:async()=>{LD(',
    'r("form.description","发布或编辑知识库文章，支持多语言和 Markdown 格式。")' =>
        'boardText("支持 Markdown 和 HTML。每种语言各写一篇文章。","Use Markdown or HTML. Write one article for each language.")',
];
