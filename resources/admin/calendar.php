<?php

return [
    'jL({type:"node",start_time:FT.round(d.start.getTime()/1e3),end_time:FT.round(d.end.getTime()/1e3)})'
        => 'jL(boardRankQuery("node",n,r))',
    'jL({type:"user",start_time:FT.round(u.start.getTime()/1e3),end_time:FT.round(u.end.getTime()/1e3)})'
        => 'jL(boardRankQuery("user",o,l))',
    '["nodeTrafficRank",d.start,d.end]' => '["nodeTrafficRank",n,r]',
    '["userTrafficRank",u.start,u.end]' => '["userTrafficRank",o,l]',
    't("dashboard:trafficRank.nodeTrafficRank")' => 't("dashboard:trafficRank.nodeTrafficRank"),boardZone()',
    't("dashboard:trafficRank.userTrafficRank")' => 't("dashboard:trafficRank.userTrafficRank"),boardZone()',
];
