<?php

$button = 'children:[Q.jsx(Xot,{asChild:!0,children:Q.jsx("div",{className:"flex cursor-pointer';
$node = 'p.map(e=>Q.jsx(Zot,{delayDuration:200,children:Q.jsxs(Yot,{';
$user = 'm.map(e=>Q.jsx(Zot,{children:Q.jsxs(Yot,{';
$empty = 'Q.jsx("div",{className:"animate-pulse",children:t("common:loading")})';

return [
    'function eKt({className:e}){' => 'function eKt({className:e}){const [rankFocus,setRankFocus]=H.useState(null);',
    '_=m[0]?.value||1;return Q.jsxs("div",{className:Im("grid gap-4 md:grid-cols-2",e),children:[' =>
        '_=m[0]?.value||1;return Q.jsxs("div",{className:Im("grid gap-4 md:grid-cols-2",e),children:[
            rankFocus&&Q.jsx(BoardRankDialog,{focus:rankFocus,close:()=>setRankFocus(null)}),',
    $node . $button => $node . str_replace('className:', '...boardRankButton(e,"node",setRankFocus),className:', $button),
    $user . $button => $user . str_replace('className:', '...boardRankButton(e,"user",setRankFocus),className:', $button),
    $empty . '})})]}),Q.jsxs(s8e,{children:[Q.jsx(o8e,{className:"flex-none pb-2"' =>
        'boardRankEmpty(h,t)})})]}),Q.jsxs(s8e,{children:[Q.jsx(o8e,{className:"flex-none pb-2"',
    $empty . '})})]})]})}const tKt=' => 'boardRankEmpty(g,t)})})]})]})}const tKt=',
];
