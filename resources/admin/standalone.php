<?php

// AdminCurrencyAssets loads this map against the pinned, unmodified admin entry.
// Only strip complete machine components and their call sites from that build.
/** @var string $bundle */
if (hash('sha256', $bundle) !== 'f04f09a95bfdb04fa5132e336bf87c364d4e360cb95774872ff18eb69e9bcd77') {
    throw new RuntimeException('Review standalone node support for the new admin bundle.');
}

$span = static function (string $first, string $after) use ($bundle): string {
    $start = strpos($bundle, $first);
    $end = $start === false ? false : strpos($bundle, $after, $start + strlen($first));
    if ($end === false || substr_count($bundle, $first) !== 1) {
        throw new RuntimeException('Unexpected admin component boundary: ' . $first);
    }
    return substr($bundle, $start, $end - $start);
};

return [
    // Remove route, sidebar entry, API client, load helpers and the whole machine page.
    $span('{path:"machine",lazy:', '{path:"group",lazy:') => '',
    $span('{id:"machine-management",', '{id:"node-manage",') => '',
    $span('const LT=OL(),DT=()=>IL(LT+"/server/machine/fetch")', 'var jT={exports:') => '',
    // Preserve the table filter and drawer used by other pages.
    $span('function e3t({token:e,installCommand:t,', 'function i3t({column:e,title:t,options:n})') => '',
    $span('function r3t({table:e,refetch:t,machines:n})', 'g3t=m7e,p3t=f7e,m3t=_7e,') => 'const ',
    $span('const S3t={cpu:{label:"CPU",', 'function V3t({table:e,refetch:t})') => '',
    $span('const c5t=[{label:"1h",hours:1,limit:60}', 'function v5t(){') => '',

    // Node editor. Loading assignments in Promise.all would break group and route selection.
    ',machine_id:dy().optional().nullable(),enabled:uy().optional().nullable()' => '',
    ',machine_id:null,enabled:null' => '',
    'x.reset({...i,machine_id:d?.machine_id??null,enabled:d?.enabled??null})' => 'x.reset(i)',
    '[b,y]=H.useState([]),x=Nv({resolver:Mv(n)' => 'x=Nv({resolver:Mv(n)',
    'const[e,t,n,i]=await Promise.all([iD(),aD(),$L(),DT()])' => 'const[e,t,n]=await Promise.all([iD(),aD(),$L()])',
    ',y((i.data||[]).filter(e=>!1!==e.is_active))' => '',
    $span(',Q.jsx($y,{control:x.control,name:"machine_id",', ']})}),Q.jsxs(ftt,{className:"flex flex-row items-center justify-between border-t') => '',

    // Node list, including mobile columns, filters, polling and links from the old page.
    $span(',q5t=e=>u5t[e].dot,K5t=', 'const Z5t=(e,t,n)=>') => ';',
    $span('{id:"machine",accessorFn:', '{accessorKey:"host",header:') => '',
    $span(',u=[{label:c("columns.deployment.standalone")', ',h=async n=>') => '',
    $span('e.getColumn("machine")&&Q.jsx(', 'e.getColumn("group_ids")&&') => '',
    $span(',{data:k}=pC({queryKey:["machineList"]', 'H.useEffect(()=>{o({"drag-handle":g') => ';',
    ',machine:!g,online:!g' => ',online:!g',
    'groups:r,machines:s}){const o=e.getState()' => 'groups:r}){const o=e.getState()',
    'groups:S||[],machines:b,isLoading:C' => 'groups:S||[],isLoading:C',
    'groups:o,machines:a,isLoading:l' => 'groups:o,isLoading:l',
    'groups:o,machines:a}),draggable:s' => 'groups:o}),draggable:s',
    '["type","machine","online","rate","group_ids"]' => '["type","online","rate","group_ids"]',
    $span('const{t:u}=jy("server"),{openNewNode:h}=u4t(),g=t.get("machine_id")', 'Q.jsx(HGt,{table:e,toolbar:e=>Q.jsx(x5t,') =>
        'return Q.jsx("div",{className:"space-y-4",children:[',
];
