import json,sys,os,time,urllib.request,hashlib
meta=json.load(open('work/meta.json'))
skip=sys.argv[1:]
for t,m in meta.items():
    if t=="File:Dog.ogg": continue
    if m.get('missing'): continue
    fn='dl/'+hashlib.md5(t.encode()).hexdigest()[:10]+'_'+t.split(':',1)[1].replace('/','_')[:60].replace(' ','_')
    if os.path.exists(fn) and os.path.getsize(fn)>0: continue
    if m['size']>60_000_000: print('too big',t); continue
    for i in range(6):
        try:
            req=urllib.request.Request(m['url'].split('?')[0],headers={'User-Agent':'AnimalSoundResearch/1.0 (licence-checked audio research; python-urllib)'})
            open(fn,'wb').write(urllib.request.urlopen(req,timeout=120).read()); break
        except Exception as e:
            print('retry',t,e,flush=True); time.sleep(30*(i+1))
    time.sleep(4)
    print('ok',t,flush=True)
