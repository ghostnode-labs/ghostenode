import sys,json,re
titles=[l.strip() for l in open(sys.argv[1]) if l.strip()]
sys.argv=[sys.argv[0]]
exec(open('tools/search.py').read().split("for q in sys.argv")[0])
out={}
for i in range(0,len(titles),20):
    chunk=titles[i:i+20]
    r=api({'action':'query','titles':'|'.join(chunk),'prop':'imageinfo','iiprop':'url|extmetadata|size|mime|timestamp'})
    for p in r['query']['pages'].values():
        if 'imageinfo' not in p: out[p['title']]={'missing':True};continue
        ii=p['imageinfo'][0];m=ii['extmetadata']
        g=lambda k:re.sub(r'\s+',' ',re.sub('<[^>]+>','',m.get(k,{}).get('value',''))).strip()
        out[p['title']]={'url':ii['url'],'page':'https://commons.wikimedia.org/wiki/'+p['title'].replace(' ','_'),
         'licence':g('LicenseShortName'),'licence_url':g('LicenseUrl'),'artist':g('Artist'),'credit':g('Credit'),
         'desc':g('ImageDescription')[:300],'attr_req':g('AttributionRequired'),'usage':g('UsageTerms'),'size':ii['size']}
json.dump(out,open('work/meta.json','w'),ensure_ascii=False,indent=1)
print(len(out))
