<?php

// The list of articles. The components are in library.js and edit-page.js.
/** @var string $bundle */
$start = strpos($bundle, 'function X2t({refreshData:e,dialogTrigger:t,');
$end = $start === false ? false : strpos($bundle, 'function Q2t(', $start);
if ($end === false) {
    throw new RuntimeException('Review the article form for the new admin bundle.');
}

return [
    // The form was a dialog. Now the buttons open BoardArticlePage.
    substr($bundle, $start, $end - $start) =>
        'function X2t({dialogTrigger:e,defaultFormValues:t}){return Q.jsx(BoardOpen,{path:"/config/knowledge",id:t?.id,trigger:e,label:jy("knowledge").t("form.add")})}',
    '{path:"knowledge",lazy:' => '{path:"knowledge/edit/:id",Component:BoardArticlePage},{path:"knowledge",lazy:',
    '{accessorKey:"category",header:({column:e})=>Q.jsx(eQt,{column:e,title:n("columns.category")}),cell:({row:e})=>Q.jsx(nKt,{variant:"secondary",className:"max-w-[180px] truncate",children:e.getValue("category")}),enableSorting:!0,size:1800}' =>
        '...BoardKnowledgeColumns(n)',
    // The toolbar was wider than a small window.
    'className:"flex flex-wrap items-center gap-2 sm:flex-nowrap",children:[Q.jsx(X2t,{refreshData:t})' =>
        'className:"flex flex-wrap items-center gap-2",children:[Q.jsx(BoardListMemory,{name:"articles",table:e}),Q.jsx(X2t,{}),Q.jsx(BoardMerge,{articles:e.options.data,onMerged:t})',
    // The sort order is saved for the whole list, so sorting needs the whole list in its own order.
    'gE.success("排序保存成功")}):o(!0)},_=NGt({data:a,columns:e4t(' =>
        'gE.success(boardText("排序保存成功","The order is saved.","Порядок сохранён."))}):(n([]),r([]),o(!0))},_=NGt({data:a,columns:e4t(',
];
