<?php

// Puts BoardEditor of editor.js in place of the Markdown box for plans.
return [
    'Q.jsx(f2t,{style:{height:"300px"},value:e.value||"",renderHTML:e=>u.render(e),onChange:({text:t})=>e.onChange(t),config:{view:{menu:!0,md:!0,html:!1},canView:{menu:!0,md:!0,html:!1,fullScreen:!1,hideMenu:!1}},className:"rounded-md border"})' =>
        'Q.jsx(BoardEditor,{value:e.value,onChange:e.onChange,render:e=>u.render(e),label:c("plan.form.content.label"),plan:!0,variables:BoardPlanVariables()})',
    // The editor shows the result, so the plan form needs no preview.
    ',Q.jsxs(Lf,{variant:"outline",size:"sm",className:"h-8",type:"button",onClick:()=>l(!a),children:[a?Q.jsx(Vat,{className:"mr-2 h-3.5 w-3.5"}):Q.jsx(Wat,{className:"mr-2 h-3.5 w-3.5"}),c(a?"plan.form.content.preview_button.hide":"plan.form.content.preview_button.show")]})' => '',
];
