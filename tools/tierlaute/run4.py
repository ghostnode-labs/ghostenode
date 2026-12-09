import sys
sys.argv=[sys.argv[0]]
exec(open('tools/search.py').read().split("for q in sys.argv")[0])
import time
QS=["Yellowstone sound library wolf","Yellowstone sound library coyote","Yellowstone sound library elk","Yellowstone sound library fox","Yellowstone sound library bison","Yellowstone sound library raven","Yellowstone sound library bear","Yellowstone sound library pika","Yellowstone sound library frog","Yellowstone sound library owl","Yellowstone sound library bird","Sonothèque ADVL XC","Yellowstone sound library otter","Yellowstone sound library bat"]
seen=set()
for q in QS:
    print('##',q,flush=True)
    try: res=search(q,25)
    except Exception as e: print('err',flush=True); continue
    for t,l,a,u,s in res:
        if t in seen: continue
        seen.add(t)
        if OK.match(l) and 'SA' not in l and 'NC' not in l and not t.lower().endswith(('.mid','.midi','.pdf')) and (s or 0)>8000 and not re.search('LL-Q|Nl-|En-|pone\.|LibriVox|gramophone',t):
            print('  ',t,'|',l,'|',a[:30].replace('\n',' '),'|',s,flush=True)
