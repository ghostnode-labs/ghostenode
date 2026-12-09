import sys,re,time,urllib.request,urllib.parse
UA={'User-Agent':'AnimalSoundResearch/1.0'}
seen=set()
for k in sys.argv[1:]:
    u='https://opengameart.org/art-search-advanced?'+urllib.parse.urlencode({'keys':k,'field_art_type_tid[]':13})
    h=urllib.request.urlopen(urllib.request.Request(u,headers=UA),timeout=30).read().decode()
    print('##',k)
    for m in re.finditer(r'<a href="(/content/[^"]+)"[^>]*>([^<]+)</a>',h):
        if m.group(1) in seen or m.group(1)=='/content/faq': continue
        seen.add(m.group(1)); print(' ',m.group(1),m.group(2).strip())
    time.sleep(1.5)
