<?php

// The list of announcements. BoardNoticePage is in notices.js.
/** @var string $bundle */
$start = strpos($bundle, 'function U2t({refetch:e,dialogTrigger:t,');
$end = $start === false ? false : strpos($bundle, 'function $2t(', $start);
if ($end === false) {
    throw new RuntimeException('Review the announcement form for the new admin bundle.');
}

return [
    // The form was a dialog. Now the buttons open a page.
    substr($bundle, $start, $end - $start) =>
        'function U2t({dialogTrigger:e,defaultFormValues:t}){return Q.jsx(BoardOpen,{path:"/config/notice",id:t?.id,trigger:e,label:jy("notice").t("form.add.button")})}',
    '{path:"notice",lazy:' => '{path:"notice/edit/:id",Component:BoardNoticePage},{path:"notice",lazy:',
    'children:[!i&&Q.jsx(U2t,{refetch:t}),' => 'children:[Q.jsx(BoardListMemory,{name:"notices",table:e}),!i&&Q.jsx(U2t,{}),',
];
