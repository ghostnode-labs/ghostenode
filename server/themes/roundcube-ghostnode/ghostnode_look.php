<?php
// SPDX-License-Identifier: GPL-3.0-or-later
/**
 * GhostNode-Look für Roundcube (eigenes kleines Plugin, eingespielt von „ghostnode mail webmail an“ nach plugins/ghostnode_look):
 * lädt auf jeder Seite ein Zusatz-CSS über dem mitgelieferten Skin „Elastic“ (dunkel, Cyan #38d5e6 / Gold #f3c262) und ein
 * winziges Script, das den dunklen Modus von Elastic als Vorgabe setzt (wer im Menü „hell“ wählt, behält hell).
 * Ändert keine Dateien von Roundcube; ohne dieses Plugin läuft Roundcube unverändert mit Elastic.
 * Eigener Code für GhostNode Labs – gelesen wurde nur die Plugin-Doku von Roundcube (rcube_plugin: include_stylesheet/include_script).
 */
class ghostnode_look extends rcube_plugin
{
    public $noajax = true;

    public function init()
    {
        $this->include_stylesheet('ghostnode.css');
        $this->include_script('ghostnode.js');
    }
}
