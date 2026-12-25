<?php

// The plan list. The components are in plans.js.
/** @var string $bundle */
$start = strpos($bundle, '{accessorKey:"group",header:({column:e})=>Q.jsx(eQt,{column:e,title:t("plan.columns.group")})');
$end = $start === false ? false : strpos($bundle, '{accessorKey:"prices",', $start);
if ($end === false) {
    throw new RuntimeException('Review the plan list for the new admin bundle.');
}

return [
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
