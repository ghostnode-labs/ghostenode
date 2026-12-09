import sys,os,json,glob,hashlib,re
sys.path.insert(0,'tools')
exec(open('tools/clip.py').read())
exec(open('tools/spec.py').read())
meta=json.load(open('work/meta.json'))
only=sys.argv[1:]
os.makedirs('out',exist_ok=True)
res=json.load(open('work/built.json')) if os.path.exists('work/built.json') else {}
def commons_path(t):
    fn=hashlib.md5(t.encode()).hexdigest()[:10]+'_'
    g=glob.glob('dl/'+fn+'*'); g=[x for x in g if not x.endswith('.part')]
    return g[0] if g else None
MAN=json.load(open('tools/manual.json')) if os.path.exists('tools/manual.json') else {}
for s in SPEC:
    if only and s['slug'] not in only: continue
    p=s['path'] if s['src']=='oga' else commons_path(s['title_file'])
    if (not p or not os.path.exists(p)) and s['slug'] in ALT:
        s=dict(ALT[s['slug']]); p=s['path']; print('ALT',s['slug'])
    if not p or not os.path.exists(p): print('MISSING',s['slug']); continue
    if s['author']=='LION_AUTHORS': s['author']=meta[s['title_file']]['artist']
    st,ln,d=pick(p,manual=MAN.get(s['slug']))
    o1,o2=render(p,s['slug'],st,ln,'out')
    l=lufs(o1)
    g=0.0
    for _ in range(3):
        if l is None or abs(l+16)<=0.5: break
        g+=(-16-l)*0.8
        o1,o2=render(p,s['slug'],st,ln,'out',gain=g); l=lufs(o1)
    dd=dur(o1)
    res[s['slug']]=dict(slug=s['slug'],label_de=s['label_de'],emoji=s['emoji'],file_opus=os.path.basename(o1),file_mp3=os.path.basename(o2),
      duration=round(dd,2),title=s['title_file'].replace('File:',''),author=s['author'],licence=s['licence'],licence_url=s['licence_url'],source_url=s['source_url'],
      orig_duration=round(d,1),win_start=round(st,2),size_opus=os.path.getsize(o1),size_mp3=os.path.getsize(o2),lufs=lufs(o1))
    print(s['slug'],res[s['slug']]['duration'],res[s['slug']]['size_opus'],res[s['slug']]['size_mp3'],res[s['slug']]['lufs'],'from',round(d,1),'@',round(st,2),flush=True)
json.dump(res,open('work/built.json','w'),ensure_ascii=False,indent=1)
