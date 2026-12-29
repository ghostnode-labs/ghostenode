/* SPDX-License-Identifier: AGPL-3.0-only
 * GhostBuild: die Prüfregeln als reine Funktionen – dieselbe Datei für den Browser (pcbau.js) und den Node-Test.
 * Teile tragen die kurzen Schlüssel aus tools/build-pcteile.php. Ein fehlender Wert heißt „unbekannt“ und ergibt nie „passt“.
 * Stufen: passt · nicht · hinweis · unbekannt
 */
(function (root) {
    'use strict';

    const MEHRFACH = ['ram', 'ssd', 'fan', 'monitor', 'light', 'acc'];
    const hat = v => v !== undefined && v !== null && v !== '';
    const liste = v => Array.isArray(v) ? v : [];
    const anzahl = l => liste(l).reduce((n, x) => n + (x.q || 1), 0);

    const sockel = s => hat(s) ? String(s).replace(/^2 x /, '').replace(/ Narrow$/, '').replace('1151v2', '1151') : null;
    const chipNr = cs => { const m = /\b([ABCHQXZW])(\d{3})/.exec(cs || ''); return m ? { b: m[1], n: +m[2] } : null; };

    /** LGA 1151 gibt es zweimal: 100er/200er-Chipsätze (Skylake, Kaby Lake) und 300er (Coffee Lake) */
    function lga1151(cpu, mb) {
        const c = chipNr(mb.cs);
        if (!c || !hat(cpu.ma)) return null;
        const neu = c.n >= 300 || (c.b === 'C' && (c.n === 242 || c.n === 246));
        const coffee = /^Coffee Lake/.test(cpu.ma);
        if (!coffee && !/^(Skylake|Kaby Lake)/.test(cpu.ma)) return null;
        return neu === coffee;
    }

    function biosNoetig(cpu, mb) {
        if (hat(cpu.y) && hat(mb.y) && cpu.y > mb.y) return true;
        const c = chipNr(mb.cs), s = sockel(mb.s), ma = cpu.ma || '';
        if (!c) return false;
        if (s === 'AM5') return c.n >= 600 && c.n < 700 && /Zen 5/.test(ma);
        if (s === 'AM4') return c.n < 500 && /Zen 3/.test(ma);
        if (s === 'LGA 1700') return c.n >= 600 && c.n < 700 && /Raptor Lake/.test(ma);
        return false;
    }

    /** Leistungsaufnahme: CPU (PPT, sonst TDP mit Zuschlag) + Grafikkarte + übrige Teile, Netzteil mit 35 % Reserve */
    function watt(s) {
        const cpu = s.cpu, gpu = s.gpu;
        let c = 0, g = 0, voll = true;
        if (cpu) {
            if (hat(cpu.ppt)) c = Math.max(cpu.ppt, cpu.tdp || 0);
            else if (hat(cpu.tdp)) c = Math.round(cpu.tdp * 1.35);
            else voll = false;
        }
        if (gpu) { if (hat(gpu.tdp)) g = gpu.tdp; else voll = false; }
        let rest = 55 + 4 * liste(s.ram).reduce((n, x) => n + (x.t.q || 2) * x.q, 0)
            + liste(s.ssd).reduce((n, x) => n + (x.t.st === 'HDD' ? 10 : 6) * x.q, 0)
            + 3 * liste(s.fan).reduce((n, x) => n + (x.t.q || 1) * x.q, 0)
            + (s.cooler && s.cooler.w === 1 ? 15 : 0);
        const summe = c + g + rest;
        return { cpu: c, gpu: g, rest, summe, empfohlen: Math.max(350, Math.ceil(summe * 1.35 / 50) * 50), vollstaendig: voll };
    }

    function pruefe(s) {
        const out = [];
        const add = (key, stufe, kats, text) => out.push({ key, stufe, kats, text });
        const { cpu, mb, gpu, psu, cooler } = s, gehaeuse = s['case'];
        const ram = liste(s.ram), ssd = liste(s.ssd), fan = liste(s.fan), monitore = liste(s.monitor);
        const w = watt(s);

        // CPU und Mainboard
        if (cpu && mb) {
            const a = sockel(cpu.s), b = sockel(mb.s);
            if (b && /^Integrated/.test(b)) add('sockel', 'nicht', ['cpu', 'mb'], 'Dieses Mainboard hat einen fest verlöteten Prozessor.');
            else if (!a || !b) add('sockel', 'unbekannt', ['cpu', 'mb'], 'Sockel von Prozessor oder Mainboard ist nicht angegeben.');
            else if (a !== b) add('sockel', 'nicht', ['cpu', 'mb'], 'Sockel passt nicht: Prozessor ' + a + ', Mainboard ' + b + '.');
            else if (a === 'LGA 1151' && lga1151(cpu, mb) === false) add('sockel', 'nicht', ['cpu', 'mb'], 'LGA 1151: Chipsatz ' + mb.cs + ' unterstützt ' + cpu.ma + ' nicht.');
            else if (a === 'LGA 1151' && lga1151(cpu, mb) === null) add('sockel', 'unbekannt', ['cpu', 'mb'], 'LGA 1151 gibt es in zwei Generationen – CPU-Liste des Mainboards prüfen.');
            else {
                add('sockel', 'passt', ['cpu', 'mb'], 'Sockel ' + a + ' passt.');
                if (biosNoetig(cpu, mb)) add('bios', 'hinweis', ['cpu', 'mb'], 'Der Prozessor ist neuer als das Mainboard – eventuell ist vorher ein BIOS-Update nötig.');
            }
        }

        // Arbeitsspeicher
        if (ram.length) {
            const module = ram.reduce((n, x) => hat(x.t.q) ? n + x.t.q * x.q : NaN, 0);
            const gb = ram.reduce((n, x) => hat(x.t.gb) ? n + x.t.gb * x.q : NaN, 0);
            if (mb) {
                if (!hat(mb.rt) || ram.some(x => !hat(x.t.rt))) add('ramtyp', 'unbekannt', ['ram', 'mb'], 'RAM-Typ von Speicher oder Mainboard ist nicht angegeben.');
                else if (ram.some(x => x.t.rt !== mb.rt)) add('ramtyp', 'nicht', ['ram', 'mb'], 'RAM-Typ passt nicht: das Mainboard braucht ' + mb.rt + '.');
                else add('ramtyp', 'passt', ['ram', 'mb'], mb.rt + ' passt zum Mainboard.');

                if (!hat(mb.sl) || isNaN(module)) add('ramzahl', 'unbekannt', ['ram', 'mb'], 'Zahl der Riegel oder Steckplätze ist nicht angegeben.');
                else if (module > mb.sl) add('ramzahl', 'nicht', ['ram', 'mb'], module + ' Riegel, aber nur ' + mb.sl + ' Steckplätze.');
                else add('ramzahl', 'passt', ['ram', 'mb'], module + ' von ' + mb.sl + ' Steckplätzen belegt.');

                if (!hat(mb.rm) || isNaN(gb)) add('rammax', 'unbekannt', ['ram', 'mb'], 'Höchstmenge des Mainboards oder Größe des Speichers ist nicht angegeben.');
                else if (gb > mb.rm) add('rammax', 'nicht', ['ram', 'mb'], gb + ' GB sind mehr als die ' + mb.rm + ' GB, die das Mainboard verträgt.');
                else add('rammax', 'passt', ['ram', 'mb'], gb + ' GB liegen im Rahmen des Mainboards.');

                if (ram.some(x => x.t.so === 1)) {
                    if (mb.ff === 'ATX' || mb.ff === 'Micro ATX' || mb.ff === 'EATX') add('sodimm', 'nicht', ['ram', 'mb'], 'Notebook-Speicher (SO-DIMM) passt nicht in dieses Mainboard.');
                    else add('sodimm', 'unbekannt', ['ram', 'mb'], 'Notebook-Speicher (SO-DIMM): nur wenige kleine Mainboards nehmen ihn – bitte prüfen.');
                } else if (ram.some(x => !hat(x.t.so))) add('sodimm', 'unbekannt', ['ram', 'mb'], 'Bauform des Speichers ist nicht angegeben.');
            }
            if (cpu) {
                if (!liste(cpu.rt).length || ram.some(x => !hat(x.t.rt))) add('ramcpu', 'unbekannt', ['ram', 'cpu'], 'Unterstützte Speichertypen des Prozessors sind nicht angegeben.');
                else if (ram.some(x => !cpu.rt.includes(x.t.rt))) add('ramcpu', 'nicht', ['ram', 'cpu'], 'Der Prozessor unterstützt nur ' + cpu.rt.join(' und ') + '.');
                else add('ramcpu', 'passt', ['ram', 'cpu'], 'Speichertyp passt zum Prozessor.');
                if (hat(cpu.rm) && gb > cpu.rm) add('rammaxcpu', 'hinweis', ['ram', 'cpu'], 'Der Prozessor ist nur für bis zu ' + cpu.rm + ' GB angegeben.');
            }
            const s1 = cpu ? sockel(cpu.s) : mb ? sockel(mb.s) : null;
            if (ram.some(x => x.t.reg === 1) && /^(AM4|AM5|LGA 1(15\d|200|700|851))$/.test(s1 || '')) add('reg', 'nicht', ['ram', 'cpu', 'mb'], 'Registered-Speicher läuft nicht auf Desktop-Sockeln.');
            else if (ram.some(x => x.t.ecc === 1)) add('ecc', 'hinweis', ['ram'], 'ECC-Speicher: Fehlerkorrektur nur, wenn Prozessor und Mainboard sie unterstützen.');
            if (ram.length > 1 && new Set(ram.map(x => x.t.i || x.t.n)).size > 1) add('rammix', 'hinweis', ['ram'], 'Gemischte Speicher-Sätze können instabil laufen – besser ein gemeinsamer Satz.');
            if (module === 1 || module === 3) add('ramkanal', 'hinweis', ['ram'], module + ' Riegel: Zweikanal-Betrieb erst mit Paaren.');
        }

        // Gehäuse
        if (mb && gehaeuse) {
            if (!hat(mb.ff) || !liste(gehaeuse.mb).length) add('format', 'unbekannt', ['mb', 'case'], 'Formfaktor von Mainboard oder Gehäuse ist nicht angegeben.');
            else if (!gehaeuse.mb.includes(mb.ff)) add('format', 'nicht', ['mb', 'case'], 'Das Gehäuse nimmt kein ' + mb.ff + '-Mainboard (nur ' + gehaeuse.mb.join(', ') + ').');
            else add('format', 'passt', ['mb', 'case'], mb.ff + ' passt ins Gehäuse.');
        }
        if (gpu && gehaeuse) {
            if (!hat(gpu.len) || !hat(gehaeuse.gl)) add('gpulaenge', 'unbekannt', ['gpu', 'case'], 'Länge der Grafikkarte oder Platz im Gehäuse ist nicht angegeben.');
            else if (gpu.len > gehaeuse.gl) add('gpulaenge', 'nicht', ['gpu', 'case'], 'Grafikkarte ist ' + gpu.len + ' mm lang, das Gehäuse fasst ' + gehaeuse.gl + ' mm.');
            else if (gehaeuse.gl - gpu.len < 10) add('gpulaenge', 'hinweis', ['gpu', 'case'], 'Sehr knapp: nur ' + (gehaeuse.gl - gpu.len) + ' mm Luft für die Grafikkarte.');
            else add('gpulaenge', 'passt', ['gpu', 'case'], 'Grafikkarte passt in der Länge (' + gpu.len + ' von ' + gehaeuse.gl + ' mm).');
            if (cooler && cooler.w === 1) add('radgpu', 'hinweis', ['gpu', 'case', 'cooler'], 'Ein Radiator vorne nimmt der Grafikkarte Platz weg.');

            const dick = hat(gpu.sw) ? Math.ceil(gpu.sw) : null, min = hat(gpu.ew) ? Math.ceil(gpu.ew) : null;
            if (!hat(gehaeuse.sl) || (dick === null && min === null)) add('gpuslots', 'unbekannt', ['gpu', 'case'], 'Slot-Breite der Grafikkarte oder Slot-Zahl des Gehäuses ist nicht angegeben.');
            else if ((dick !== null ? dick : min) > gehaeuse.sl) add('gpuslots', 'nicht', ['gpu', 'case'], 'Grafikkarte braucht ' + (dick !== null ? dick : min) + ' Slots, das Gehäuse hat ' + gehaeuse.sl + '.');
            else if (dick === null) add('gpuslots', 'unbekannt', ['gpu', 'case'], 'Wie dick der Kühler der Grafikkarte ist, ist nicht angegeben.');
            else add('gpuslots', 'passt', ['gpu', 'case'], 'Slot-Breite passt (' + dick + ' von ' + gehaeuse.sl + ').');
        }

        // CPU-Kühler
        if (cpu && cooler) {
            const c = sockel(cpu.s), l = liste(cooler.s).map(sockel);
            const gleich = { 'LGA 2011-3': 'LGA 2011', 'AM3+': 'AM3', 'FM2+': 'FM2', 'TR4': 'sTR4' };
            const aehnlich = { 'LGA 1851': 'LGA 1700', 'AM5': 'AM4' };
            if (!c || !l.length) add('kuehlersockel', 'unbekannt', ['cooler', 'cpu'], 'Unterstützte Sockel des Kühlers sind nicht angegeben.');
            else if (l.includes(c) || (gleich[c] && l.includes(gleich[c]))) add('kuehlersockel', 'passt', ['cooler', 'cpu'], 'Kühler unterstützt ' + c + '.');
            else if (aehnlich[c] && l.includes(aehnlich[c])) add('kuehlersockel', 'unbekannt', ['cooler', 'cpu'], 'Kühler nennt ' + aehnlich[c] + ', aber nicht ' + c + ' – Halterung beim Hersteller prüfen.');
            else add('kuehlersockel', 'nicht', ['cooler', 'cpu'], 'Kühler unterstützt ' + c + ' nicht.');

            const last = hat(cpu.ppt) ? cpu.ppt : cpu.tdp;
            const knapp = hat(last) && (
                (cooler.fl === 1 && last > 65) ||
                (cooler.w === 0 && hat(cooler.ht) && ((cooler.ht < 75 && last > 95) || (cooler.ht < 135 && last >= 130))) ||
                (cooler.w === 1 && hat(cooler.rad) && cooler.rad <= 140 && last > 150));
            if (knapp) add('kuehlung', 'hinweis', ['cooler', 'cpu'], 'Für bis zu ' + last + ' W wirkt dieser Kühler knapp bemessen (Faustregel nach Bauform).');
        }
        if (cpu && !cooler) {
            if (cpu.k === 0) add('ohnekuehler', 'hinweis', ['cpu', 'cooler'], 'Dem Prozessor liegt kein Kühler bei – bitte einen wählen.');
            else if (!hat(cpu.k)) add('ohnekuehler', 'unbekannt', ['cpu', 'cooler'], 'Ob dem Prozessor ein Kühler beiliegt, ist nicht angegeben.');
        }
        if (cooler && gehaeuse) {
            if (!hat(cooler.w)) add('kuehlerhoehe', 'unbekannt', ['cooler', 'case'], 'Bauart des Kühlers ist unklar – Platz im Gehäuse beim Hersteller prüfen.');
            else if (cooler.w === 0) {
                if (!hat(cooler.ht) || !hat(gehaeuse.ch)) add('kuehlerhoehe', 'unbekannt', ['cooler', 'case'], 'Kühlerhöhe oder Platz im Gehäuse ist nicht angegeben.');
                else if (cooler.ht > gehaeuse.ch) add('kuehlerhoehe', 'nicht', ['cooler', 'case'], 'Kühler ist ' + cooler.ht + ' mm hoch, das Gehäuse fasst ' + gehaeuse.ch + ' mm.');
                else if (gehaeuse.ch - cooler.ht < 3) add('kuehlerhoehe', 'hinweis', ['cooler', 'case'], 'Sehr knapp: Kühler ' + cooler.ht + ' mm, Platz ' + gehaeuse.ch + ' mm.');
                else add('kuehlerhoehe', 'passt', ['cooler', 'case'], 'Kühlerhöhe passt (' + cooler.ht + ' von ' + gehaeuse.ch + ' mm).');
            } else {
                add('radiator', 'unbekannt', ['cooler', 'case'], 'Ob das Gehäuse einen ' + (hat(cooler.rad) ? cooler.rad + '-mm-' : '') + 'Radiator aufnimmt, steht nicht in den Daten.');
                if (hat(cooler.rad) && cooler.rad >= 280 && /Mini ITX/.test(gehaeuse.ff || '')) add('radklein', 'hinweis', ['cooler', 'case'], 'Großer Radiator in einem Mini-ITX-Gehäuse: oft kein Platz.');
            }
        }

        // Netzteil
        if (psu && gehaeuse) {
            const f = liste(gehaeuse.pf);
            if (!hat(psu.ff) || !f.length) add('ntformat', 'unbekannt', ['psu', 'case'], 'Netzteil-Formfaktor des Gehäuses oder Netzteils ist nicht angegeben.');
            else if (f.includes(psu.ff)) add('ntformat', 'passt', ['psu', 'case'], psu.ff + '-Netzteil passt ins Gehäuse.');
            else if (/^SFX/.test(psu.ff) && f.includes('ATX')) add('ntformat', 'hinweis', ['psu', 'case'], psu.ff + '-Netzteil im ATX-Gehäuse braucht ein Adapterblech.');
            else add('ntformat', 'nicht', ['psu', 'case'], 'Das Gehäuse nimmt kein ' + psu.ff + '-Netzteil (nur ' + f.join(', ') + ').');
            if (!hat(psu.len) || !hat(gehaeuse.pl)) add('ntlaenge', 'unbekannt', ['psu', 'case'], 'Netzteil-Länge oder Platz im Gehäuse ist nicht angegeben.');
            else if (psu.len > gehaeuse.pl) add('ntlaenge', 'nicht', ['psu', 'case'], 'Netzteil ist ' + psu.len + ' mm lang, das Gehäuse fasst ' + gehaeuse.pl + ' mm.');
            else add('ntlaenge', 'passt', ['psu', 'case'], 'Netzteil-Länge passt.');
        }
        if (psu && gehaeuse && hat(gehaeuse.ps)) add('ntdabei', 'hinweis', ['psu', 'case'], 'Das Gehäuse bringt schon ein ' + gehaeuse.ps + '-W-Netzteil mit.');
        if (psu && (cpu || gpu)) {
            const k = ['psu', 'cpu', 'gpu'];
            if (!hat(psu.w)) add('leistung', 'unbekannt', k, 'Leistung des Netzteils ist nicht angegeben.');
            else if (psu.w < w.summe) add('leistung', 'nicht', k, 'Netzteil hat ' + psu.w + ' W, gebraucht werden etwa ' + w.summe + ' W.');
            else if (!w.vollstaendig) add('leistung', 'unbekannt', k, 'Verbrauch nicht vollständig bekannt – Netzteil selbst prüfen.');
            else if (psu.w < w.empfohlen) add('leistung', 'hinweis', k, 'Wenig Reserve: empfohlen sind ' + w.empfohlen + ' W, gewählt ' + psu.w + ' W.');
            else add('leistung', 'passt', k, psu.w + ' W reichen (empfohlen ' + w.empfohlen + ' W).');
        }
        if (psu && mb) {
            const cp = liste(mb.cp), acht = cp.filter(p => p === 8).length;
            if (!hat(psu.eps)) add('eps', 'unbekannt', ['psu', 'mb'], 'CPU-Stromstecker des Netzteils sind nicht angegeben.');
            else if (psu.eps < 1) add('eps', 'nicht', ['psu', 'mb'], 'Dem Netzteil fehlt der CPU-Stromstecker (EPS).');
            else if (!cp.length) add('eps', 'unbekannt', ['psu', 'mb'], 'Welche CPU-Stecker das Mainboard braucht, ist nicht angegeben.');
            else if (psu.eps < acht) add('eps', 'hinweis', ['psu', 'mb'], 'Mainboard hat ' + acht + ' EPS-Buchsen, das Netzteil ' + psu.eps + ' Stecker (einer reicht meist).');
            else add('eps', 'passt', ['psu', 'mb'], 'CPU-Stromstecker reichen.');
        }
        if (psu && gpu) {
            const k = ['psu', 'gpu'];
            if (!Array.isArray(gpu.pc) || (!gpu.pc.some(v => v > 0) && !(hat(gpu.tdp) && gpu.tdp <= 75))) add('pcie', 'unbekannt', k, 'Stromanschlüsse der Grafikkarte sind nicht angegeben.');
            else {
                const [p6, p8, hp, x6] = gpu.pc, alt = p6 + p8, neu = hp + x6;
                if (!alt && !neu) add('pcie', 'passt', k, 'Die Grafikkarte braucht keinen Stromstecker.');
                else if ((alt && !hat(psu.p8)) || (neu && !hat(psu.hp))) add('pcie', 'unbekannt', k, 'PCIe-Stecker des Netzteils sind nicht angegeben.');
                else if (alt > (psu.p8 || 0)) add('pcie', 'nicht', k, 'Grafikkarte braucht ' + alt + ' PCIe-Stecker, das Netzteil hat ' + psu.p8 + '.');
                else if (neu > (psu.hp || 0)) {
                    const braucht = !hat(gpu.tdp) || gpu.tdp <= 300 ? 2 : gpu.tdp <= 450 ? 3 : 4;
                    if (hat(psu.p8) && psu.p8 - alt >= braucht) add('pcie', 'hinweis', k, 'Kein 12V-2x6-Stecker am Netzteil – nur mit dem Adapter der Grafikkarte (' + braucht + ' × 8-Pin).');
                    else if (hat(psu.p8)) add('pcie', 'nicht', k, 'Netzteil hat weder 12V-2x6 noch genug 8-Pin-Stecker für den Adapter.');
                    else add('pcie', 'unbekannt', k, 'PCIe-Stecker des Netzteils sind nicht angegeben.');
                } else add('pcie', 'passt', k, 'Stromstecker für die Grafikkarte sind vorhanden.');
            }
        }

        // Laufwerke
        if (ssd.length) {
            const alle = [];
            for (const x of ssd) for (let i = 0; i < x.q; i++) alle.push(x.t);
            const istM2 = t => /^M\.2/.test(t.ff || '');
            const m2 = alle.filter(istM2), rest = alle.filter(t => !istM2(t));
            const sata = rest.filter(t => /^SATA/.test(t['if'] || ''));
            if (alle.some(t => !hat(t.ff))) add('bauform', 'unbekannt', ['ssd'], 'Bei einem Laufwerk ist die Bauform nicht angegeben.');
            if (rest.some(t => /^(SAS|PATA|U\.2)/.test(t['if'] || ''))) add('anschluss', 'hinweis', ['ssd'], 'SAS-, U.2- und PATA-Laufwerke brauchen einen eigenen Controller oder Adapter.');
            if (rest.some(t => t.ff === 'PCIe')) add('steckkarte', 'hinweis', ['ssd', 'mb'], 'Eine PCIe-Steckkarten-SSD braucht einen freien PCIe-Steckplatz.');
            if (m2.length && mb) {
                if (!Array.isArray(mb.m2)) add('m2', 'unbekannt', ['ssd', 'mb'], 'M.2-Steckplätze des Mainboards sind nicht angegeben.');
                else {
                    const laenge = t => +((/M\.2-(\d\d)(\d+)/.exec(t.ff) || [])[2] || 0);
                    const moeglich = m2.map(t => mb.m2.map((sl, i) => (!sl[0].length || sl[0].includes(laenge(t))) ? i : -1).filter(i => i >= 0));
                    const belegt = [];   // Steckplatz → Laufwerk (Zuordnung mit Umhängen)
                    const setze = (d, gesehen) => moeglich[d].some(i => {
                        if (gesehen.has(i)) return false;
                        gesehen.add(i);
                        if (belegt[i] === undefined || setze(belegt[i], gesehen)) { belegt[i] = d; return true; }
                        return false;
                    });
                    const passen = m2.filter((_, d) => setze(d, new Set())).length;
                    if (m2.length > mb.m2.length) add('m2', 'nicht', ['ssd', 'mb'], m2.length + ' M.2-Laufwerke, aber nur ' + mb.m2.length + ' Steckplätze.');
                    else if (passen < m2.length) add('m2', 'nicht', ['ssd', 'mb'], 'Kein M.2-Steckplatz in der passenden Länge.');
                    else if (mb.m2.some(sl => !sl[0].length)) add('m2', 'unbekannt', ['ssd', 'mb'], 'Die Länge mancher M.2-Steckplätze ist nicht angegeben.');
                    else add('m2', 'passt', ['ssd', 'mb'], 'M.2-Laufwerke passen (' + m2.length + ' von ' + mb.m2.length + ' Steckplätzen).');
                    if (m2.some(t => /SATA/.test(t['if'] || '')) && !mb.m2.some(sl => sl[2])) add('m2sata', 'unbekannt', ['ssd', 'mb'], 'M.2-SATA läuft nicht in jedem Steckplatz – Handbuch prüfen.');
                    const gen = Math.max(0, ...mb.m2.map(sl => sl[1]));
                    const sg = Math.max(0, ...m2.map(t => +((/PCIe (\d)/.exec(t['if'] || '') || [])[1] || 0)));
                    if (gen && sg > gen) add('m2gen', 'hinweis', ['ssd', 'mb'], 'PCIe-' + sg + '.0-SSD läuft hier nur mit PCIe ' + gen + '.0.');
                }
            }
            if (sata.length && mb) {
                if (!hat(mb.sa)) add('sata', 'unbekannt', ['ssd', 'mb'], 'SATA-Anschlüsse des Mainboards sind nicht angegeben.');
                else if (sata.length > mb.sa) add('sata', 'nicht', ['ssd', 'mb'], sata.length + ' SATA-Laufwerke, aber nur ' + mb.sa + ' Anschlüsse.');
                else add('sata', 'passt', ['ssd', 'mb'], 'SATA-Anschlüsse reichen.');
            }
            if (gehaeuse) {
                const n35 = rest.filter(t => t.ff === '3.5"').length, n25 = rest.filter(t => t.ff === '2.5"').length;
                if (n35 || n25) {
                    if ((n35 && !hat(gehaeuse.b3)) || (n25 && !hat(gehaeuse.b2))) add('schacht', 'unbekannt', ['ssd', 'case'], 'Einbauplätze des Gehäuses sind nicht angegeben.');
                    else if (n35 > (gehaeuse.b3 || 0) || n25 + n35 > (gehaeuse.b2 || 0) + (gehaeuse.b3 || 0)) add('schacht', 'nicht', ['ssd', 'case'], 'Nicht genug Einbauplätze für die 2,5″/3,5″-Laufwerke.');
                    else if (n25 > (gehaeuse.b2 || 0)) add('schacht', 'hinweis', ['ssd', 'case'], '2,5″-Laufwerke brauchen einen Adapter für den 3,5″-Schacht.');
                    else add('schacht', 'passt', ['ssd', 'case'], 'Einbauplätze reichen.');
                }
            }
        }

        // Lüfter
        if (fan.length && gehaeuse) {
            const gesamt = fan.reduce((n, x) => n + (x.t.q || 1) * x.q, 0);
            if (fan.some(x => hat(x.t.sz) && x.t.sz !== 120 && x.t.sz !== 140)) add('luefter', 'hinweis', ['fan', 'case'], 'Nicht jedes Gehäuse nimmt andere Größen als 120 und 140 mm.');
            add('lueftzahl', 'unbekannt', ['fan', 'case'], 'Lüfterplätze stehen nicht in den Daten – ' + gesamt + ' Lüfter beim Gehäuse prüfen.');
        }

        // Bild
        if (cpu && !gpu) {
            if (cpu.ig === '') add('bild', 'nicht', ['cpu', 'gpu'], 'Kein Bild: der Prozessor hat keine Grafikeinheit – Grafikkarte wählen.');
            else if (!hat(cpu.ig)) add('bild', 'unbekannt', ['cpu', 'gpu'], 'Ob der Prozessor eine Grafikeinheit hat, ist nicht angegeben.');
            else add('bild', 'passt', ['cpu', 'gpu'], 'Bild über die Grafikeinheit des Prozessors.');
        }
        if (monitore.length && gpu) {
            const da = gpu.o || null;
            if (!da || monitore.some(x => !liste(x.t.o).length)) add('monitor', 'unbekannt', ['monitor', 'gpu'], 'Anschlüsse von Monitor oder Grafikkarte sind nicht angegeben.');
            else if (monitore.some(x => !x.t.o.some(p => da[p] > 0))) add('monitor', 'hinweis', ['monitor', 'gpu'], 'Ein Monitor hat keinen passenden Anschluss zur Grafikkarte – Adapter nötig.');
            else if (anzahl(monitore) > Object.values(da).reduce((a, b) => a + b, 0)) add('monitor', 'hinweis', ['monitor', 'gpu'], 'Mehr Monitore als Ausgänge an der Grafikkarte.');
            else add('monitor', 'passt', ['monitor', 'gpu'], 'Monitor-Anschlüsse passen.');
        } else if (monitore.length && cpu) add('monitor', 'unbekannt', ['monitor', 'mb'], 'Die Bildausgänge des Mainboards stehen nicht in den Daten.');

        return { checks: out, watt: w };
    }

    /** Setup, in dem ein Kandidat eingesetzt ist (bei Mehrfach-Kategorien zusätzlich) */
    function mit(s, kat, teil) {
        const n = Object.assign({}, s);
        n[kat] = MEHRFACH.includes(kat) ? liste(s[kat]).concat([{ t: teil, q: 1 }]) : teil;
        return n;
    }

    /** Urteil über einen Kandidaten: nur Prüfungen, an denen seine Kategorie beteiligt ist. „Kein Bild“ blendet nichts aus. */
    function urteil(s, kat, teil) {
        let nicht = false, unbekannt = 0;
        for (const c of pruefe(mit(s, kat, teil)).checks) {
            if (!c.kats.includes(kat) || c.key === 'bild' || c.key === 'ohnekuehler') continue;
            if (c.stufe === 'nicht') nicht = true; else if (c.stufe === 'unbekannt') unbekannt++;
        }
        return { nicht, unbekannt };
    }

    /** Was der Vorschlag als zeitgemäß ansieht (Stand der Daten: Oktober 2026) – Prozessor, Mainboard und Grafikkarte sollen nicht aus alten Beständen kommen */
    const AKTUELL = { jahr: 2026, spanne: 4, sockel: ['AM5', 'LGA 1851', 'LGA 1700'], gpu: /^(GeForce RTX|Radeon RX|Arc B)/ };
    const alter = t => t.y >= 2000 && t.y <= AKTUELL.jahr ? AKTUELL.jahr - t.y : 20;
    const zeitgemaess = (kat, t) => !['cpu', 'mb', 'gpu'].includes(kat) || (alter(t) <= AKTUELL.spanne && (kat !== 'cpu' || AKTUELL.sockel.includes(t.s)) && (kat !== 'gpu' || AKTUELL.gpu.test(t.cs || '')));
    /** Ohne diese Teile läuft kein PC: hat die Marke nichts Passendes, kommt das Teil von einem anderen Hersteller */
    const PFLICHT = ['cpu', 'mb', 'gpu', 'ram', 'ssd', 'case', 'cooler', 'psu'];

    /** Kleiner ist besser – nur für „Setup der Marke vorschlagen“ */
    function vorliebe(kat, t, s) {
        switch (kat) {
            case 'cpu': return (AKTUELL.sockel.includes(t.s) ? 0 : 5000) + Math.abs((t.co || 0) - 8) * 50 + alter(t) * 100 + Math.abs((t.tdp || 0) - 105) / 10;
            case 'mb': return (t.ff === 'ATX' ? 0 : 500) + alter(t) * 100 + (/^AMD B|^Intel B/.test(t.cs || '') ? 0 : 50) + (t.wl ? 0 : 20) + (t.sl === 4 ? 0 : 30);
            case 'gpu': return (AKTUELL.gpu.test(t.cs || '') ? 0 : 5000) + alter(t) * 100 + Math.abs((t.gb || 0) - 16) * 10 + Math.abs((t.tdp || 0) - 250) / 10;
            case 'ram': return (t.q === 2 ? 0 : 1000) + Math.abs((t.gb || 0) - 32) * 10 + Math.abs((t.sp || 0) - (t.rt === 'DDR4' ? 3600 : 6000)) / 1000 + (t.so === 1 ? 5000 : 0);
            case 'ssd': return (/PCIe/.test(t['if'] || '') ? 0 : 5000) + Math.abs((t.gb || 0) - 2000);
            case 'psu': { const ziel = watt(s).empfohlen; return !t.w ? 1e6 : t.w >= ziel ? t.w - ziel : 1e5 + ziel - t.w; }
            case 'cooler': { const last = s.cpu ? (s.cpu.ppt || s.cpu.tdp || 0) : 0; return last >= 130 ? (t.w === 1 && t.rad >= 240 ? Math.abs(t.rad - 360) / 100 : 10) : (t.w === 0 ? 0 : 5); }
            case 'fan': return (t.sz === 120 ? 0 : 10) + (t.pwm === 1 ? 0 : 5);
            case 'case': return /Mid Tower/.test(t.ff || '') ? 0 : 1;
            case 'monitor': return Math.abs((t.in || 0) - 27) + Math.abs((t.ry || 0) - 1440) / 100;
            default: return 0;
        }
    }

    const VORSCHLAG = ['cpu', 'mb', 'gpu', 'ram', 'ssd', 'case', 'cooler', 'fan', 'psu', 'monitor', 'keyboard', 'mouse', 'headset'];

    /**
     * Freie Plätze mit Teilen der Marke füllen – nur, was nach den bekannten Werten passt. daten = { kat: [Teile] }
     * Pflichtteile ohne passendes Marken-Teil kommen von anderen Herstellern (fremd: true).
     */
    function vorschlag(s, marke, daten) {
        let jetzt = Object.assign({}, s);
        const neu = [], ohne = [];
        const suche = (kat, erlaubt) => {
            const l = liste(daten[kat]).filter(t => erlaubt(t) && zeitgemaess(kat, t))
                .map(t => [vorliebe(kat, t, jetzt), t])
                .sort((a, b) => a[0] - b[0] || (b[1].y || 0) - (a[1].y || 0) || String(a[1].n).localeCompare(String(b[1].n)));
            let best = null;
            for (const [, t] of l) {
                const u = urteil(jetzt, kat, t);
                if (u.nicht) continue;
                if (!best || u.unbekannt < best.u) best = { t, u: u.unbekannt };
                if (best.u === 0) break;
            }
            return best;
        };
        for (const kat of VORSCHLAG) {
            if (MEHRFACH.includes(kat) ? liste(jetzt[kat]).length : jetzt[kat]) continue;
            let best = suche(kat, t => t.h === marke), fremd = false;
            if (!best && PFLICHT.includes(kat)) { best = suche(kat, t => t.h !== marke); fremd = !!best; }
            if (!best) { ohne.push(kat); continue; }
            jetzt = mit(jetzt, kat, best.t);
            neu.push({ kat, t: best.t, fremd });
        }
        return { neu, ohne };
    }

    const api = { MEHRFACH, pruefe, watt, urteil, mit, vorschlag, VORSCHLAG };
    if (typeof module !== 'undefined' && module.exports) module.exports = api;
    else root.PcCheck = api;
})(typeof window !== 'undefined' ? window : globalThis);
