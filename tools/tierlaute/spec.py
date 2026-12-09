# coding: utf-8
CC0='CC0 1.0'; CC0U='https://creativecommons.org/publicdomain/zero/1.0/deed.de'
BY3U='https://creativecommons.org/licenses/by/3.0/deed.de'; BY4U='https://creativecommons.org/licenses/by/4.0/deed.de'; BY2U='https://creativecommons.org/licenses/by/2.0/deed.de'
PDFWS='Public Domain (PD-USGov-FWS)'
C='https://commons.wikimedia.org/wiki/'
def cm(slug,label,emoji,title,author,lic,licu,**kw):
    return dict(slug=slug,label_de=label,emoji=emoji,src='commons',title_file=title,author=author,licence=lic,licence_url=licu,
        source_url=C+title.replace(' ','_'),**kw)
def og(slug,label,emoji,path,page,author,lic,licu,title,**kw):
    return dict(slug=slug,label_de=label,emoji=emoji,src='oga',path=path,author=author,licence=lic,licence_url=licu,
        source_url='https://opengameart.org/content/'+page,title_file=title,**kw)
FWS='U.S. Fish and Wildlife Service'
SPEC=[
 cm('wolf-heulen','Wolf (Heulen)','🐺','File:Wolf howls.ogg',FWS,PDFWS,'https://commons.wikimedia.org/wiki/Template:PD-USGov-FWS'),
 cm('katze-miauen','Katze (Miauen)','🐱','File:Meow of a Siamese cat - freemaster2.wav','freemaster2 (Freesound)',CC0,CC0U),
 og('katze-schnurren','Katze (Schnurren)','😻','dl/oga/cat_purrsleepy_loop.wav','cat-purr-meow','Kerzoven',CC0,CC0U,'Cat Purr & Meow'),
 og('hund-bellen','Hund (Bellen)','🐶','dl/oga/x_dog/Dog/Raw/Dog Bark.wav','dog-sounds','pauliuw',CC0,CC0U,'Dog sounds'),
 cm('hase-kaninchen','Hase/Kaninchen','🐰','File:Rabbit oinks and squeaks.wav','kessir (Freesound)',CC0,CC0U),
 cm('pferd','Pferd (Wiehern)','🐴','File:Wiehern.ogg','Hü.','Public Domain (Commons: gemeinfrei, vom Urheber freigegeben)','https://commons.wikimedia.org/wiki/File:Wiehern.ogg'),
 cm('schaf','Schaf','🐑','File:Sheep bleat.ogg','Eviatar Bach',CC0,CC0U),
 cm('ziege','Ziege','🐐','File:Herd of goats bleating.ogg','stephan (PDSounds)','Public Domain (PDSounds)','https://commons.wikimedia.org/wiki/File:Herd_of_goats_bleating.ogg'),
 cm('schwein','Schwein','🐷','File:Pig grunt - Erdie.ogg','erdie (Freesound)','CC BY 3.0',BY3U),
 cm('esel','Esel','🫏','File:157763 felix-blume a-donkey-is-braying-in-his-enclosure-in-south-of-france.wav','felix-blume (Freesound)',CC0,CC0U),
 cm('huhn','Huhn','🐔','File:Chickens demanding food.ogg','alys (PDSounds)','Public Domain (PDSounds)','https://commons.wikimedia.org/wiki/File:Chickens_demanding_food.ogg'),
 cm('hahn','Hahn (Krähen)','🐓','File:Medium rooster crowing.ogg','alys (PDSounds)','Public Domain (PDSounds)','https://commons.wikimedia.org/wiki/File:Medium_rooster_crowing.ogg'),
 cm('enten','Enten','🦆','File:Ducks landing in water.ogg',FWS,PDFWS,'https://commons.wikimedia.org/wiki/Template:PD-USGov-FWS'),
 cm('gaense','Gänse','🪿','File:Geese Honking (loud).ogg',FWS,PDFWS,'https://commons.wikimedia.org/wiki/Template:PD-USGov-FWS'),
 cm('eule','Eule (Waldkauz)','🦉','File:Tawny owl calling at night in Tuntorp, Brastad, Sweden.ogg','W.carter','CC BY 4.0',BY4U),
 cm('rabe','Rabe','🐦‍⬛','File:Common Raven.ogg','G. McGrane','Public Domain (Commons: gemeinfrei, vom Urheber freigegeben)','https://commons.wikimedia.org/wiki/File:Common_Raven.ogg'),
 cm('kraehe','Krähe (Nebelkrähe)','🐦‍⬛','File:Corvus cornix.ogg','Oona Räisänen (Mysid)','Public Domain (Commons: gemeinfrei, vom Urheber freigegeben)','https://commons.wikimedia.org/wiki/File:Corvus_cornix.ogg'),
 cm('amsel','Amsel','🐦','File:Common blackbird singing denoised.flac','tinga (Freesound)',CC0,CC0U),
 cm('moewe','Möwe (Silbermöwe)','🪽','File:XC707075 - European Herring Gull - Larus argentatus.mp3','Sonothèque ADVL (xeno-canto XC707075)',CC0,CC0U),
 cm('frosch','Frosch (Grasfrosch)','🐸','File:Grasfrosch Paarungsrufe.OGG','Rabe19','Public Domain (Commons: gemeinfrei, vom Urheber freigegeben)','https://commons.wikimedia.org/wiki/File:Grasfrosch_Paarungsrufe.OGG'),
 og('grille','Grille','🦗','dl/oga/cricketsounds090613.wav','cricket-sounds','syncopika',CC0,CC0U,'cricket sounds'),
 cm('biene','Biene (Bienenstock)','🐝','File:Honeybee-hive.ogg','Skinkie',CC0,CC0U),
 cm('hummel','Hummel','🐝','File:Bombus buzz.ogg','Oona Räisänen (Mysid)','Public Domain (Commons: gemeinfrei, vom Urheber freigegeben)','https://commons.wikimedia.org/wiki/File:Bombus_buzz.ogg'),
 cm('loewe','Löwe','🦁','File:Lionroar.wav','LION_AUTHORS','CC BY 4.0',BY4U),
 cm('tiger','Tiger','🐯','File:439280 schots angry-tiger.wav','schots (Freesound)',CC0,CC0U),
 og('baer','Bär (Knurren)','🐻','dl/oga/x_bear/ogg/bear_01.ogg','bear-growls','AntumDeluge (Aufbereitung), Quelle: '+FWS,CC0,CC0U,'Bear Growls'),
 cm('elefant','Elefant','🐘','File:Elephant voice - trumpeting.ogg','தகவலுழவன் (Tha. Uzhavan)',CC0,CC0U),
 cm('affe-schimpanse','Affe (Schimpanse)','🐵','File:Pant-hoot call made by a male chimpanzee.ogg','Pawel Fedurek et al.','CC BY 4.0',BY4U),
 cm('bruellaffe','Brüllaffe','🐒','File:Howler monkey.ogg',"David O'Hara",'CC BY 3.0',BY3U),
 cm('delfin','Delfin','🐬','File:161691 felixblume dolphin-screaming-underwater-in-caribbean-sea-mexico.wav','Felix.Blume (Freesound)',CC0,CC0U),
 cm('wal','Wal (Buckelwal)','🐋','File:Humpbackwhale2.ogg','Spyrogumas',CC0,CC0U),
 cm('robbe','Robbe (Seebär)','🦭','File:Arctocephalus forsteri - sound.ogg','Department of Conservation (NZ)','CC BY 4.0',BY4U),
 cm('waschbaer','Waschbär','🦝','File:Baby Raccoon Chatter 1.flac','jnargus','CC BY 3.0',BY3U),
 cm('hyaene','Hyäne (Lachen)','🐾','File:Giggling call of a spotted hyena (Crocuta crocuta) - 1472-6785-10-9-S1.oga','Mathevon N, Koralek A, Weldele M, Glickman S, Theunissen F','CC BY 2.0',BY2U),
 og('fledermaus','Fledermaus','🦇','dl/oga/x_bat/ogg/bat_01.ogg','bat-screeches','AntumDeluge (Aufbereitung), Aufnahme: polymorpheva (Freesound)',CC0,CC0U,'Bat Screeches'),
 cm('papagei','Papagei (Graupapagei)','🦜','File:Psittacus erithacus making some noise.ogg','Amada44','CC BY 3.0',BY3U),
 cm('wellensittich','Wellensittich','🦜','File:Budgerigar chirping.ogg','mary905 (PDSounds)','Public Domain (PDSounds)','https://commons.wikimedia.org/wiki/File:Budgerigar_chirping.ogg'),
 og('pfau','Pfau','🦚','dl/oga/peacockscream.flac','peacock-scream','qubodup',CC0,CC0U,'Peacock scream'),
 cm('schlange-klapperschlange','Schlange (Klapperschlange)','🐍','File:Rattlesnake.ogg',FWS,PDFWS,'https://commons.wikimedia.org/wiki/Template:PD-USGov-FWS'),
 cm('elch','Elch/Wapiti (Röhren)','🫎','File:Elkbellow.ogg',FWS,PDFWS,'https://commons.wikimedia.org/wiki/Template:PD-USGov-FWS'),
 cm('alligator','Alligator (Brüllen)','🐊','File:Alligatorbellow1.ogg',FWS,PDFWS,'https://commons.wikimedia.org/wiki/Template:PD-USGov-FWS'),
 cm('singschwan','Singschwäne','🦢','File:Tundra swans.ogg',FWS,PDFWS,'https://commons.wikimedia.org/wiki/Template:PD-USGov-FWS'),
 cm('eistaucher','Eistaucher','🐦','File:Loons.ogg',FWS,PDFWS,'https://commons.wikimedia.org/wiki/Template:PD-USGov-FWS'),
 og('zebra','Zebra','🦓','dl/oga/zebra.flac','zebra-whinny','AntumDeluge (Aufbereitung); Aufnahme: Peet J van Eeden','CC BY 4.0',BY4U,'Zebra Whinny'),
]

ALT={a['slug']:a for a in [
 og('katze-miauen','Katze (Miauen)','🐱','dl/oga/cat_softmew.wav','cat-purr-meow','Kerzoven',CC0,CC0U,'Cat Purr & Meow'),
 og('schaf','Schaf','🐑','dl/oga/sheep_baa.ogg','sheep-baa','AntumDeluge (Aufbereitung), Aufnahme: mikewest (Freesound)',CC0,CC0U,'Sheep Baa'),
 og('ziege','Ziege','🐐','dl/oga/goat.wav','goat-bleat','leone','CC BY 4.0',BY4U,'Goat bleat'),
 og('huhn','Huhn','🐔','dl/oga/x_chicken/Chicken Sound Effect.ogg','chicken-sound-effect','IMadeIt','CC BY 3.0',BY3U,'Chicken Sound Effect'),
 og('kraehe','Krähe','🐦‍⬛','dl/oga/crow_caw.wav','crow-caw','zeroisnotnull',CC0,CC0U,'Crow caw'),
 og('moewe','Möwe','🪽','dl/oga/Seagull_Ambient_1.wav','solo-seagull-sound-effects','Rango Mango',CC0,CC0U,'Solo Seagull Sound Effects'),
 og('frosch','Frosch','🐸','dl/oga/croak_01_0.mp3','frog-croaks','EZduzziteh',CC0,CC0U,'Frog Croaks'),
 og('biene','Biene','🐝','dl/oga/x_bee/bee.wav','single-bee-sound','IMadeIt','CC BY 3.0',BY3U,'Single Bee sound'),
 og('waschbaer','Waschbär','🦝','dl/oga/x_raccoon/ogg/raccoon_chatter_baby_01.ogg','raccoon-chatter','jnargus (Aufbereitung: AntumDeluge)','CC BY 3.0',BY3U,'Raccoon Chatter'),
]}
