import sys
sys.argv=[sys.argv[0]]
exec(open('tools/search.py').read().split("for q in sys.argv")[0])
import time
QS=["red fox barking","fox vocalization","dog barking recording","dogs barking freesound","puppy bark","cow mooing recording","cattle moo","goat bleating recording","duck quacking","mallard quack","coyote howling","wolves howling","wolf pack howl","rat squeak","mouse squeaking","hamster","guinea pig","crow cawing","hooded crow","owl hooting","barn owl","horse neighing","horse whinny recording","pig oink","cat hiss","cat purring freesound","frog croaking","lynx","snake hiss","sea lion bark","seal call","sea otter","sheep baaing","dragon roar"]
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
