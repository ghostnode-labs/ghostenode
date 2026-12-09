import sys,json
sys.argv=[sys.argv[0]]
exec(open('tools/search.py').read().split("for q in sys.argv")[0])
import re
Q={
'fuchs':['red fox call','Vulpes vulpes sound','fox scream'],
'wolf':['wolf howl','Canis lupus howling'],
'hund':['dog barking','dog bark'],
'katze':['cat meow','cat purring','purr'],
'hase':['rabbit sound','Oryctolagus cuniculus','hare'],
'ratte':['rat squeak','Rattus'],'maus':['mouse squeak','Mus musculus sound'],
'pferd':['horse neigh','horse whinny'],'kuh':['cow moo','cattle mooing'],'schaf':['sheep bleat','sheep baa'],
'ziege':['goat bleat','goat sound'],'schwein':['pig grunt','pig oink'],'esel':['donkey bray','donkey'],
'huhn':['hen cluck','chicken clucking'],'hahn':['rooster crow','cockerel crowing'],'ente':['duck quack','mallard call'],
'gans':['goose honk','goose call'],'eule':['owl hoot','tawny owl','Strix aluco'],'rabe':['raven croak','crow caw','Corvus'],
'amsel':['blackbird song','Turdus merula'],'moewe':['gull call','seagull'],'frosch':['frog croak','frog call'],
'grille':['cricket chirp','cricket stridulation'],'biene':['bee buzz','bumblebee','honey bee sound'],
'loewe':['lion roar'],'tiger':['tiger roar','tiger growl'],'baer':['bear growl','bear roar'],
'elefant':['elephant trumpet','elephant call'],'affe':['monkey call','chimpanzee','howler monkey','gibbon'],
'delfin':['dolphin clicks','dolphin whistle'],'wal':['whale song','humpback whale','whale call'],
'robbe':['seal sound','sea lion bark','harbour seal'],'otter':['otter call','otter sound'],'waschbaer':['raccoon'],
'hyaene':['hyena laugh','hyena call'],'kojote':['coyote howl','coyote'],'luchs':['lynx'],'fledermaus':['bat echolocation','bat call'],
'papagei':['parrot','budgerigar','cockatoo'],'pfau':['peacock call','peafowl'],'schlange':['snake hiss','rattlesnake'],
'drache':['dragon roar','monster growl','creature roar'],
}
only=sys.argv[1:]
import sys as s2
