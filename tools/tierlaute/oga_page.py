import sys,re,time,urllib.request,html
UA={'User-Agent':'AnimalSoundResearch/1.0'}
for slug in sys.argv[1:]:
    u='https://opengameart.org/content/'+slug
    try: h=urllib.request.urlopen(urllib.request.Request(u,headers=UA),timeout=30).read().decode()
    except Exception as e: print(slug,'ERR',e); continue
    lic=re.findall(r'href="(https?://creativecommons\.org/[^"]+|https?://www\.gnu\.org/[^"]+|https?://opensource\.org/[^"]+)"',h)
    lic=sorted(set(lic))
    title=re.search(r'<title>(.*?)</title>',h,re.S); 
    auth=re.search(r"field-name-author-submitter.*?<span class='username'><a[^>]*>(.*?)</a>",h,re.S)
    files=[f for f in re.findall(r'(?:href|src)="(https://opengameart.org/sites/default/files/[^"]+)"',h) if not re.search(r'/styles/|/pictures/|license_images|/archive/|audio_preview',f)]
    prev=re.findall(r'(https://opengameart.org/sites/default/files/audio_preview/[^"]+)',h)
    desc=re.search(r'field-name-body.*?<p>(.*?)</div>',h,re.S)
    lt=re.findall(r'field-name-field-art-licenses.*?</div>\s*</div>',h,re.S)
    lt=re.sub('<[^>]+>',' ',lt[0]) if lt else ''
    print('==',slug,'|',html.unescape(re.sub('<[^>]+>','',title.group(1)).strip()) if title else '','|',re.sub(r'\s+',' ',lt)[:120])
    print('  lic:',lic[:3]);print('  auth:',[x for x in (auth.groups() if auth else []) if x])
    print('  files:',[f.split('/')[-1] for f in files][:12],'prev:',[p.split('/')[-1] for p in prev][:2])
    print('  desc:',re.sub(r'\s+',' ',html.unescape(re.sub('<[^>]+>','',desc.group(1))))[:200] if desc else '')
    time.sleep(1.5)
