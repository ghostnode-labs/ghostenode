/* SPDX-License-Identifier: AGPL-3.0-only
 * GhostLinks – Scanner: Dekodieren im Worker, damit die Seite nicht ruckelt. Bibliothek: zxing-wasm 3.1.9 (MIT, enthält zxing-cpp,
 * Apache-2.0; assets/vendor, unverändert), WASM vom eigenen Server – nie vom CDN der Bibliothek. Bilder verlassen den Browser nicht. */
'use strict';
const BASE = '../vendor/zxing-wasm-3.1.9/';
importScripts(BASE + 'reader.js');
// Ohne eigene locateFile lädt die Bibliothek ihre WASM-Datei von einem CDN – deshalb immer auf den eigenen Ordner umlenken
const ready = self.ZXingWASM.prepareZXingModule({ overrides: { locateFile: (file, prefix) => (file.endsWith('.wasm') ? new URL(BASE + file, self.location.href).href : prefix + file) }, fireImmediately: true });
const FORMATS = ['QRCode', 'EAN13', 'EAN8', 'UPCA', 'UPCE', 'Code128', 'Code39', 'ITF', 'DataMatrix', 'Aztec', 'PDF417'];
self.onmessage = async e => {
    const { id, image } = e.data;
    try {
        await ready;
        const found = await self.ZXingWASM.readBarcodes(image, { formats: FORMATS, tryHarder: true, tryRotate: true, tryInvert: true, tryDownscale: true, maxNumberOfSymbols: 1, textMode: 'Plain' });
        self.postMessage({ id, results: found.filter(r => r.isValid && r.text !== '').map(r => ({ format: r.format, text: r.text })) });
    } catch (err) {
        self.postMessage({ id, error: String(err && err.message || err).slice(0, 200) });
    }
};
