import sys,json,urllib.request,urllib.parse,re
UA={'User-Agent':'AnimalSoundResearch/1.0 (licence-checked audio research; python-urllib)'}
def api(p):
    p['format']='json'
    u='https://commons.wikimedia.org/w/api.php?'+urllib.parse.urlencode(p)
    import time
    for i in range(8):
        try:
            time.sleep(1.2)
            return json.load(urllib.request.urlopen(urllib.request.Request(u,headers=UA),timeout=30))
        except Exception as e:
            time.sleep(5*(i+1))
    raise RuntimeError('fail')
OK=re.compile(r'^(CC0|Public domain|PD|CC BY \d|CC BY-\d|CC-BY \d|Cc-by)',re.I)
def search(q,n=12):
    r=api({'action':'query','generator':'search','gsrsearch':q+' filetype:audio','gsrnamespace':6,'gsrlimit':n,
     'prop':'imageinfo','iiprop':'url|extmetadata|size|mime','iiextmetadatafilter':'LicenseShortName|Artist|LicenseUrl|ObjectName'})
    out=[]
    for p in (r.get('query',{}).get('pages',{}) or {}).values():
        ii=p['imageinfo'][0];m=ii['extmetadata']
        lic=m.get('LicenseShortName',{}).get('value','?')
        out.append((p['title'],lic,re.sub('<[^>]+>','',m.get('Artist',{}).get('value','?'))[:50],ii['url'],ii.get('size')))
    return out
for q in sys.argv[1:]:
    print('##',q)
    for t,l,a,u,s in search(q):
        flag='OK ' if OK.match(l) and 'SA' not in l and 'NC' not in l else '-- '
        print(flag,t,'|',l,'|',a,'|',s)
