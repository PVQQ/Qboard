<?php

// The plan list. The components are in plans.js.
/** @var string $bundle */
$start = strpos($bundle, '{accessorKey:"group",header:({column:e})=>Q.jsx(eQt,{column:e,title:t("plan.columns.group")})');
$end = $start === false ? false : strpos($bundle, '{accessorKey:"prices",', $start);
if ($end === false) {
    throw new RuntimeException('Review the plan list for the new admin bundle.');
}

return [
    // The form was a dialog. Now BoardPlanPage shows it, and the buttons open that page.
    '{path:"plan",lazy:' => '{path:"plan/edit/:id",Component:BoardPlanPage},{path:"plan",lazy:',
    'onClick:()=>i(!0),children:[Q.jsx(YXt,{icon:"ion:add"}),Q.jsx("div",{children:r("plan.add")})]' =>
        'onClick:()=>HQe.navigate("/finance/plan/edit/new"),children:[Q.jsx(YXt,{icon:"ion:add"}),Q.jsx("div",{children:r("plan.add")})]',
    'onClick:()=>{r(e),i(!0)},children:[Q.jsx(tet,{className:"h-4 w-4 text-muted-foreground hover:text-foreground"}),Q.jsx("span",{className:"sr-only",children:n("plan.columns.edit")})]' =>
        'onClick:()=>HQe.navigate("/finance/plan/edit/"+e.id),children:[Q.jsx(tet,{className:"h-4 w-4 text-muted-foreground hover:text-foreground"}),Q.jsx("span",{className:"sr-only",children:n("plan.columns.edit")})]',
    'children:[Q.jsxs("div",{className:"flex flex-1 flex-wrap items-center gap-2 sm:flex-nowrap",children:[Q.jsxs(Lf,{variant:"outline",className:"space-x-2",size:"sm",' =>
        'children:[Q.jsx(BoardListMemory,{name:"plans",table:e}),Q.jsxs("div",{className:"flex flex-1 flex-wrap items-center gap-2 sm:flex-nowrap",children:[Q.jsxs(Lf,{variant:"outline",className:"space-x-2",size:"sm",',
    'mobileGridFields:["prices","users_count","group"]}),Q.jsx(l6t,{})]' => 'mobileGridFields:["prices","users_count","group"]})]',
    'const m=()=>{t(!1),i(null),d.reset(s6t)};return Q.jsx(htt,{open:e,onOpenChange:m,children:Q.jsx(XXt,{title:c(n?"plan.form.edit_title":"plan.form.add_title"),isSubmitting:s,onCancel:m,onSubmit:d.handleSubmit(async e=>{o(!0),' =>
        'return Q.jsx(H.Fragment,{children:Q.jsx(BoardPlanShell,{t:c,form:d,unsaved:d.formState.isDirty,busy:s,onSave:d.handleSubmit(async e=>{const t={...d.getValues(),prices:{...d.getValues("prices")}};return o(!0),',
    // The page says next to its button that the plan is saved.
    'e&&(gE.success(c(n?"plan.form.submit.success.update":"plan.form.submit.success.add")),m(),r())' => 'e&&r(d,t,e)',
    'n?d.reset({...s6t,...n}):d.reset(s6t)' => 'boardFillPlan(d,n)',
    // BoardPlanName shows the group.
    substr($bundle, $start, $end - $start) => '',
    'className:"max-w-32 truncate font-medium sm:max-w-72 md:max-w-[31rem]",children:e.getValue("name")})})' =>
        'className:"font-medium",children:Q.jsx(BoardPlanName,{plan:e.original})})})',
    'cell:({row:e})=>{const n=e.getValue("prices"),i=[{period:t("plan.columns.price_period.monthly"),' =>
        'cell:({row:e})=>{return Q.jsx(BoardPrices,{prices:e.getValue("prices"),t});const n=e.getValue("prices"),i=[{period:t("plan.columns.price_period.monthly"),',
    // The English label was cut off by the shortcut.
    'Q.jsx("span",{className:"hidden xl:inline-flex",children:r("placeholder")})' =>
        'Q.jsx("span",{className:"hidden xl:inline-flex",style:{minWidth:0,paddingRight:"1.75rem"},children:Q.jsx("span",{className:"truncate",children:r("placeholder")})})',
];
