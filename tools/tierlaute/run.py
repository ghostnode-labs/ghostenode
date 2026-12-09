import sys
which=sys.argv[1:]
exec(open('tools/multi.py').read())
seen=set()
for k,qs in Q.items():
    if which and k not in which: continue
    print('==',k)
    for q in qs:
        try: res=search(q,20)
        except Exception as e: print('err',q,e); continue
        for t,l,a,u,s in res:
            if t in seen: continue
            seen.add(t)
            if OK.match(l) and 'SA' not in l and 'NC' not in l and not t.lower().endswith(('.mid','.midi')) and (s or 0)>8000:
                print('  ',t,'|',l,'|',a[:30],'|',s)
