// SPDX-License-Identifier: AGPL-3.0-only
// Baut assets/stylus/ghostnode-{youtube,alle-seiten}.user.css: node tools/stylus/gen.js
// YouTubes Symbole werden am Ende ihrer Pfad-Daten erkannt (youtube-zeichen.json) – sprachunabhängig; kennt der Stil eines nicht, bleibt das Original.
const fs=require('fs'),D=__dirname,A=D+'/../../assets/';
const lies=f=>fs.readFileSync(D+'/'+f,'utf8'),grund=lies('grund.css').trimEnd();
const mitGrund=t=>t.replace(/\/\*GRUND (.+?)\*\//,(_,s)=>grund.replaceAll('@SCOPE@',s));
const sym={};for(const m of fs.readFileSync(A+'img/ui.svg','utf8').matchAll(/<symbol id="([^"]+)"[^>]*>(.*?)<\/symbol>/gs))sym[m[1]]=m[2];
// Ergänzungen im selben kantigen Stil (fehlen in ui.svg)
Object.assign(sym,{daumen:'<path d="M2 10h4v11H2zM8 10l4-8h3v7h7v4l-3 8H8z"/>',daumenrunter:'<path d="M2 3h4v11H2zM8 14l4 8h3v-7h7v-4l-3-8H8z"/>',
 auf:'<path d="M12 7l8 8-2 2-6-6-6 6-2-2z"/>',zu:'<path d="M12 17l8-8-2-2-6 6-6-6-2 2z"/>',links:'<path d="M17 4l-8 8 8 8-2.5 2L4.5 12 14.5 2z"/>',rechts:'<path d="M7 4l8 8-8 8 2.5 2 10-10L9.5 2z"/>',punkte:'<path d="M10 3h4v4h-4zM10 10h4v4h-4zM10 17h4v4h-4z"/>',vor:'<path d="M4 4l11 8-11 8zM17 4h3v16h-3z"/>',rueck:'<path d="M20 4L9 12l11 8zM4 4h3v16H4z"/>',
 untertitel:'<path fill-rule="evenodd" d="M2 4h20v16H2zM5 11v2h6v-2zM13 11v2h6v-2zM5 15v2h9v-2zM16 15v2h3v-2z"/>'});
const uri=n=>{if(!sym[n])throw Error('Zeichen fehlt: '+n);return `url("data:image/svg+xml,${("<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'>"+sym[n].replace(/"/g,"'")+'</svg>').replace(/[<>#%]/g,encodeURIComponent)}")`};
const Z=JSON.parse(lies('youtube-zeichen.json')),z=[];
const alle=[];
for(const[n,l]of Object.entries(Z)){const s=`html[dark] svg:has(> ${l.length>1?':is('+l.map(d=>`path[d$="${d}"]`).join(', ')+')':`path[d$="${l[0]}"]`})`;alle.push(s);z.push(`  ${s} { --gn-z: ${uri(n)}; }`)}
// Menüpunkte, die nur angemeldet erscheinen: über ihre Adresse
for(const[h,n]of Object.entries({'/feed/history':'uhr','/playlist?list=WL':'sanduhr','/playlist?list=LL':'daumen','/feed/you':'person','/feed/library':'ordner','/feed/playlists':'liste','/feed/downloads':'herunterladen','/feed/courses':'buch','/feed/subscriptions':'video','/gaming':'controller','/premium':'krone'})){
 const s=`html[dark] :is(ytd-guide-entry-renderer, ytd-mini-guide-entry-renderer) a[href="${h}"] yt-icon svg`;alle.push(s);z.push(`  ${s} { --gn-z: ${uri(n)}; }`)}
{const s='html[dark] ytd-notification-topbar-button-renderer yt-icon svg';alle.push(s);z.push(`  ${s} { --gn-z: ${uri('glocke')}; }`)}
const grp=alle.join(',\n  ');
z.push(`  ${grp} { background: currentColor; -webkit-mask: var(--gn-z) center / var(--gn-zg, 92%) no-repeat; mask: var(--gn-z) center / var(--gn-zg, 92%) no-repeat; }`);
z.push(`  ${alle.map(s=>s+' > *').join(',\n  ')} { visibility: hidden; }`);
z.push('  html[dark] .html5-video-player svg[viewBox="0 0 36 36"] { --gn-zg: 62%; }');
const F=[['#040609','3e41d7b17b187f69'],['rgba(4, 6, 9, .9)','a889dfda9605a358'],['var(--gn-surface)','518e925f61bdcb91','08a7c6c176cbc5c2'],['var(--gn-surface-2)','e1b64e6971040396'],
 ['var(--gn-text)','ffc2fd3a644f6275'],['var(--gn-text-2)','4a6da19e16bf221a'],['var(--gn-muted)','7e34d5baa4ea6277'],['var(--gn-accent)','2d807bb79e75606d','af7bd2f2e5a02772','1405e70a39276293'],
 ['color-mix(in srgb, var(--gn-accent), #fff 25%)','617db776af0de196','374de7a0f7f6b6a4'],['#0b2a35','fa3475c508f5dfef'],['var(--gn-on)','6216186c28b3834b','dc8af6750f0dad0d'],
 ['rgba(56, 213, 230, .12)','7f4f2c6d54836ce0','c87f6a7f05e65fc4'],['rgba(56, 213, 230, .24)','f3fc855af2285f5f','20480717de80f555']];
const B={'base-background':'#040609','raised-background':'var(--gn-surface)','menu-background':'var(--gn-surface)','additive-background':'rgba(56, 213, 230, .12)','button-chip-background-hover':'rgba(56, 213, 230, .22)','outline':'var(--gn-line)','outline-opaque':'var(--gn-line-solid)','text-primary':'var(--gn-text)','text-secondary':'var(--gn-text-2)','text-disabled':'var(--gn-muted)','call-to-action':'var(--gn-accent)'};
const farben=Object.entries(B).map(([k,v])=>`    --yt-sys-color-baseline--${k}: ${v} !important;  --yt-spec-${k}: ${v} !important;`).concat('    /* dieselben Farben unter YouTubes internen Kurznamen (Stand Januar 2027) */',F.map(([v,...k])=>'    '+k.map(x=>`--t${x}: ${v} !important;`).join('  '))).join('\n');
const logo='  :root { --gn-logo: url("data:image/webp;base64,'+fs.readFileSync(A+'img/brand/wolf-64.webp').toString('base64')+'"); }';
fs.writeFileSync(A+'stylus/ghostnode-youtube.user.css',mitGrund(lies('youtube.css')).replace('/*FARBEN*/',()=>farben).replace('/*ZEICHEN*/',()=>logo+'\n'+z.join('\n')));
fs.writeFileSync(A+'stylus/ghostnode-alle-seiten.user.css',mitGrund(lies('alle-seiten.css')));
