<?php
// Test transport only. Persist fake pages between requests to the disposable PHP server.
function mock_notion($method,$url,$headers,$body) {
    if (!in_array('Authorization: Bearer mock-notion',$headers,true)) return [401,''];
    $path = substr(parse_url($url,PHP_URL_PATH),4);
    $data = json_decode($body ?? '{}',true);
    $pages = store_read('mock-pages',[]);
    $json = fn($v)=>[200,json_encode($v)];
    $rich = fn($parts)=>array_map(fn($p)=>$p+['plain_text'=>$p['text']['content']],$parts);
    if ($path === 'users/me') return $json(['id'=>'bot']);
    if ($path === 'search') return $json(['results'=>[[
        'id'=>$data['query']==='감사노트'?'parent1':'parent2',
        'properties'=>['title'=>['title'=>[['plain_text'=>$data['query']]]]],
    ]]]);
    if ($path === 'pages' && $method === 'POST') {
        $id = 'day'.count($pages);
        if (isset($data['markdown'])) {
            if (isset($data['children']) || ($data['markdown_version'] ?? '')!=='v2'
                || $data['parent']['page_id']!=='parent2') return [400,''];
            // Keep the source available to mock block readers without parsing it as HTML.
            $parts = [['type'=>'text','text'=>['content'=>$data['markdown']]]];
        } else $parts = $data['children'][0]['paragraph']['rich_text'];
        $pages[$id] = ['id'=>$id,'parent'=>$data['parent'],'title'=>$data['properties']['title']['title'][0]['text']['content'],
            'block'=>['type'=>'paragraph','parent'=>['page_id'=>$id],'id'=>'p'.$id,
                'paragraph'=>['rich_text'=>$rich($parts)]]];
        if (isset($data['markdown'])) $pages[$id]['markdown'] = $data['markdown'];
        store_write('mock-pages',$pages);
        return $json(['id'=>$id]);
    }
    if (preg_match('#^pages/(.+)$#',$path,$m)) return $json($pages[$m[1]] ?? ['id'=>$m[1]]);
    if (preg_match('#^blocks/(.+)/children$#',$path,$m)) {
        $id=$m[1];
        if (isset($pages[$id])) return $json(['results'=>[$pages[$id]['block']]]);
        $results=[];
        foreach ($pages as $page) if ($page['parent']['page_id']===$id)
            $results[]=['id'=>$page['id'],'child_page'=>['title'=>$page['title']]];
        return $json(compact('results'));
    }
    if (preg_match('#^blocks/p(day[0-9]+)$#',$path,$m)) {
        $id=$m[1];
        if ($method==='PATCH') {
            $pages[$id]['block']['paragraph']['rich_text']=$rich($data['paragraph']['rich_text']);
            store_write('mock-pages',$pages);
        }
        return $json($pages[$id]['block']);
    }
    return [404,''];
}
