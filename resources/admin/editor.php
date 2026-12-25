<?php

// Puts BoardEditor of editor.js in place of the Markdown boxes for announcements, articles and plans.
$frame = 'Q.jsx("div",{className:"overflow-hidden rounded-md border border-input focus-within:ring-1 focus-within:ring-ring",children:';
$options = 'config:{view:{menu:!0,md:!0,html:!1},canView:{menu:!0,md:!0,html:!1,fullScreen:!1,hideMenu:!1}}';
$box = $frame . 'Q.jsx(f2t,{style:{height:"400px"},value:e.value,renderHTML:e=>l.render(e),onChange:({text:t})=>{e.onChange(t)},className:"border-none font-mono text-xs",' . $options . '})})';

return [
    'children:r("form.fields.content.label")}),Q.jsx(Yy,{children:' . $box =>
        'children:r("form.fields.content.label")}),Q.jsx(Yy,{children:Q.jsx(BoardEditor,{value:e.value,onChange:e.onChange,render:e=>l.render(e),label:r("form.fields.content.label")})',
    'children:r("form.content")}),Q.jsx(Yy,{children:' . $box . '}),Q.jsx(Qy,{className:"text-[10px]"})]})})' =>
        'children:r("form.content")}),Q.jsx(Yy,{children:Q.jsx(BoardEditor,{value:e.value,onChange:e.onChange,render:e=>l.render(e),label:r("form.content"),variables:BoardArticleVariables(),membersOnly:!0})}),Q.jsx(Qy,{className:"text-[10px]"})]})}),Q.jsx(BoardArticleTranslations,{form:a})',
    'Q.jsx(f2t,{style:{height:"300px"},value:e.value||"",renderHTML:e=>u.render(e),onChange:({text:t})=>e.onChange(t),' . $options . ',className:"rounded-md border"})' =>
        'Q.jsx(BoardEditor,{value:e.value,onChange:e.onChange,render:e=>u.render(e),label:c("plan.form.content.label"),height:320,plan:!0,variables:BoardPlanVariables()})',
    // This text was missing in the other languages.
    'r("form.description","发布或编辑系统公告，支持 Markdown 格式。")' =>
        'boardText("公告会显示在用户的仪表盘上。","Members see announcements on their dashboard.","Пользователи видят объявления на главной странице.")',
    // The editor shows the result, so the plan form needs no preview.
    ',Q.jsxs(Lf,{variant:"outline",size:"sm",className:"h-8",type:"button",onClick:()=>l(!a),children:[a?Q.jsx(Vat,{className:"mr-2 h-3.5 w-3.5"}):Q.jsx(Wat,{className:"mr-2 h-3.5 w-3.5"}),c(a?"plan.form.content.preview_button.hide":"plan.form.content.preview_button.show")]})' => '',
];
