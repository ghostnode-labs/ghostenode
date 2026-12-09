import sys,re
argv=sys.argv[1:]; sys.argv=[sys.argv[0]]
exec(open('tools/search.py').read().split("for q in sys.argv")[0])
def subcats(c):
    r=api({'action':'query','list':'categorymembers','cmtitle':c,'cmtype':'subcat','cmlimit':200})
    return [x['title'] for x in r['query']['categorymembers']]
def files(c):
    r=api({'action':'query','generator':'categorymembers','gcmtitle':c,'gcmtype':'file','gcmlimit':50,
     'prop':'imageinfo','iiprop':'url|extmetadata|size|mime','iiextmetadatafilter':'LicenseShortName|Artist'})
    out=[]
    for p in (r.get('query',{}).get('pages',{}) or {}).values():
        ii=p['imageinfo'][0]
        if not ii['mime'].startswith(('audio','application/ogg','video')): continue
        m=ii['extmetadata'];l=m.get('LicenseShortName',{}).get('value','?')
        out.append((p['title'],l,re.sub('<[^>]+>','',m.get('Artist',{}).get('value','?'))[:35].replace('\n',' '),ii['size']))
    return out
mode=argv[0]
for c in argv[1:]:
    if mode=='sub': print(c,subcats(c))
    else:
        print('##',c)
        for t,l,a,s in files(c):
            ok='OK ' if OK.match(l) and 'SA' not in l and 'NC' not in l else '-- '
            print(ok,t,'|',l,'|',a,'|',s)
