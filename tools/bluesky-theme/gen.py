# SPDX-License-Identifier: AGPL-3.0-only
# Baut assets/stylus/ghostnode-bluesky.user.css: gen.py INDEX-JS-VON-BSKY.APP (die Farbpalette steht dort; ändert Bluesky sie, neu bauen)
import os,re,sys
src=open(sys.argv[1]).read(); HIER=os.path.dirname(os.path.abspath(__file__))
pals=re.findall(r"\{white:t,black:_[^{}]*contrast_975[^{}]*\}",src)
P=[dict(re.findall(r"(\w+):'(#[0-9A-F]{6})'",p)) for p in pals]
dark=[p for p in P if p['contrast_1000']=='#000000'][0]; dim=[p for p in P if p['contrast_1000']=='#151D28'][0]
def rgb(h): return tuple(int(h[i:i+2],16) for i in(1,3,5))
s=lambda h:'%d, %d, %d'%rgb(h)
# Zielfarben (Variablen)
N={'contrast_1000':'--gn-bg','contrast_975':'--gn-bg1','contrast_950':'--gn-bg2','contrast_900':'--gn-line','contrast_800':'--gn-line2','contrast_700':'--gn-line3',
   'contrast_600':'--gn-mute2','contrast_500':'--gn-mute','contrast_400':'--gn-soft2','contrast_300':'--gn-soft','contrast_200':'--gn-soft'}
B={'primary_975':'--gn-tint1','primary_950':'--gn-tint1','primary_900':'--gn-tint2','primary_800':'--gn-tint2','primary_700':'--gn-btn-hover','primary_600':'--gn-btn-hover','primary_500':'--gn-btn','primary_400':'--gn-accent'}
T={'primary_700':'--gn-accent','primary_600':'--gn-accent','primary_500':'--gn-accent','primary_400':'--gn-accent','primary_300':'--gn-accent','primary_200':'--gn-accent'}
out=[]
def rules(p,theme):
    H='html.theme--'+theme+' '
    out.append('\n  /* ---------- Modus „%s“ ---------- */'%('Abgedunkelt' if theme=='dim' else 'Dunkel'))
    for k,v in {**N,**B}.items():
        c=s(p[k]); out.append(f'  {H}[style*="background-color: rgb({c})"] {{ background-color: var({v}) !important; }}')
    for k in ('contrast_1000','contrast_975'):
        c=s(p[k])
        if p[k]=='#000000': continue
        out.append(f'  {H}[style*="background-color: rgba({c}, 0."] {{ background-color: color-mix(in srgb, var({N[k]}) 88%, transparent) !important; }}')
    for k,v in {**{k:v for k,v in N.items() if k not in('contrast_1000','contrast_975','contrast_950','contrast_900','contrast_800','contrast_700')},'contrast_700':'--gn-mute2',**T}.items():
        c=s(p[k]); out.append(f'  {H}[style*="; color: rgb({c})"], {H}[style^="color: rgb({c})"] {{ color: var({v}) !important; }}')
        out.append(f'  {H}path[fill="{p[k]}" i] {{ fill: var({v}) !important; }}')
        if k in ('primary_500','primary_400'): out.append(f'  {H}circle[fill="{p[k]}" i] {{ fill: var(--gn-btn) !important; }}')
    for k,v in {**N,**{'primary_500':'--gn-accent','primary_400':'--gn-accent','primary_600':'--gn-accent','primary_900':'--gn-tint2','primary_800':'--gn-tint2'}}.items():
        c=s(p[k])
        for side in ('','-top','-right','-bottom','-left'):
            if side and k not in('contrast_900','contrast_800','contrast_950'): continue
            out.append(f'  {H}[style*="border{side}-color: rgb({c})"] {{ border{side}-color: var({v}) !important; }}')
rules(dim,'dim'); rules(dark,'dark')
grund=open(HIER+'/../stylus/grund.css').read().rstrip()  # gemeinsamer GhostNode-Grundstil
head=re.sub(r'/\*GRUND (.+?)\*/',lambda m:grund.replace('@SCOPE@',m[1]),open(HIER+'/head.css').read()); tail=open(HIER+'/tail.css').read()
open(HIER+'/../../assets/stylus/ghostnode-bluesky.user.css','w').write(head+'\n'.join(out)+'\n'+tail)
