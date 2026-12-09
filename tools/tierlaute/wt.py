import sys,json
ts=[l.strip() for l in open(sys.argv[1]) if l.strip()]
sys.argv=[sys.argv[0]]
exec(open('tools/search.py').read().split("for q in sys.argv")[0])
for i in range(0,len(ts),20):
    r=api({'action':'query','titles':'|'.join(ts[i:i+20]),'prop':'revisions','rvprop':'content','rvslots':'main','rvsection':0})
    for p in r['query']['pages'].values():
        c=p.get('revisions',[{}])[0].get('slots',{}).get('main',{}).get('*','')
        print('=====',p['title']);print(c[:700])
