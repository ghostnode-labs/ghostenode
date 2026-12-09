import sys
sys.argv=[sys.argv[0]]
exec(open('tools/search.py').read().split("for q in sys.argv")[0])
import time
QS=["Vulpes vulpes","fox bark scream","Canis familiaris bark","dog growl","Strix aluco","owl call","Corvus corax","Corvus corone","carrion crow call","jackdaw","Panthera leo roar","lion roaring","Tursiops truncatus","dolphin","Phoca vitulina","grey seal","sea lion","Rattus norvegicus","Mus musculus","mouse ultrasonic","Capra hircus","goat","Lynx lynx","Canis latrans","Anas platyrhynchos","Anser anser","greylag goose","Gallus gallus domesticus","Sonothèque ADVL","Sus scrofa domesticus pig","Equus asinus","Equus caballus","Ovis aries","Bos taurus","Oryctolagus cuniculus","Lepus europaeus","Panthera tigris","Ursus arctos","Loxodonta africana","Procyon lotor","Hyaena","Pavo cristatus","Psittacus erithacus","Larus","Rana temporaria","Gryllus campestris","Apis mellifera","Bombus","Megaptera novaeangliae","Lutra lutra","Pteropistrellus","Pipistrellus","Cerberus snake hiss","Naja hiss"]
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
