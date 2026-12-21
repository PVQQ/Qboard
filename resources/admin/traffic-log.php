<?php

return [
    'N8t=[{accessorKey:"record_at"' =>
        'N8t=[{accessorKey:"server_name",header:"节点名称",cell:({row:e})=>e.original.server_name},{accessorKey:"record_at"',
    'children:kS(e.original.record_at)' => 'children:e.original.record_date',
    'RS(e.original.u/parseFloat(e.original.server_rate))' => 'boardUsage(e.original,"u")',
    'RS(e.original.d/parseFloat(e.original.server_rate))' => 'boardUsage(e.original,"d")',
];
