<?php

// The page for the terms. Its components are in pages.js.
return [
    '{id:"knowledge-management",title:"nav:knowledgeManagement",label:"",href:"/config/knowledge",icon:Q.jsx(af,{size:18})}' =>
        '{id:"knowledge-management",title:"nav:knowledgeManagement",label:"",href:"/config/knowledge",icon:Q.jsx(af,{size:18})},BoardPagesEntry',
    '{path:"knowledge",lazy:' => '{path:"pages",Component:BoardPages},{path:"knowledge",lazy:',
];
