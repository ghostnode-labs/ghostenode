// SPDX-License-Identifier: AGPL-3.0-only
// GhostVoice Web – AudioWorklet: reicht die Mikrofon-Abtastwerte (Mono, Float32) an assets/js/voiceweb.js weiter.
// Eigene Umsetzung nach der Web-Audio-API (W3C, AudioWorkletProcessor). Läuft nur, solange die Seite das Mikrofon offen hat.
class GnCapture extends AudioWorkletProcessor {
    process(inputs) {
        const ch = inputs[0] && inputs[0][0];
        if (ch && ch.length) this.port.postMessage(ch.slice(0));
        return true;
    }
}
registerProcessor('gn-capture', GnCapture);
