# frozen_string_literal: false
# SPDX-License-Identifier: AGPL-3.0-only
# Test: der Programmtext, den das Root-Script in Mastodon ausführt (KDL_MSTDN_RB in server/module/36-kontodienste.sh), gegen kleine Nachbauten
# der benutzten Klassen – Schutzregeln und Abbruch mittendrin, kein echter Dienst.   ruby tools/tests/kontodienste_mastodon_test.rb
CODE = File.read(File.expand_path("../../server/module/36-kontodienste.sh", __dir__), encoding: "UTF-8")[/^KDL_MSTDN_RB='(.*?)'$/m, 1]
class Setting; def self.site_contact_username; "chefin"; end; end
class Role; attr_accessor :e,:c; def initialize(e,c);@e=e;@c=c;end; def everyone?;@e;end; def can?(*x);@c;end;end
class Tab; def self.all; @all||=[]; end; def self.find_by(h); all.find{|r| h.all?{|k,v| r.send(k).to_s==v.to_s}};end; def self.where(h); all.select{|r| h.all?{|k,v| r.send(k).to_s==v.to_s}}; end; end
class Account < Tab; INSTANCE_ACTOR_ID=-99; attr_accessor :id,:username,:l; def initialize(i,u,l=true);@id=i;@username=u;@l=l;Account.all<<self;end; def local?;@l;end; def user; User.all.find{|x| x.account_id==@id};end;end
class User < Tab; attr_accessor :id,:account_id,:role; def initialize(i,a,r);@id=i;@account_id=a;@role=r;User.all<<self;end; def account; Account.find_by(id:@account_id);end;end
class Identity < Tab; attr_accessor :provider,:uid,:user; def initialize(u,x,p="openid_connect");@uid=u;@user=x;@provider=p;Identity.all<<self;end;end
class String; def present?; !empty?; end; def casecmp?(o); casecmp(o)==0; end; end
class DeleteAccountService; def call(a,reserve_email:); raise "x" if reserve_email; u=a.user; User.all.delete(u); Identity.all.reject!{|i| i.user==u}; $del<<a.id; raise "abbruch" if ENV["BRICHT"]; end; end
$del=[]
N=Role.new(true,false); A=Role.new(false,true); V=Role.new(false,false)
Account.new(900,"mia"); Identity.new("12",User.new(1,900,N)); Account.new(901,"mod"); Identity.new("13",User.new(2,901,A)); Account.new(902,"12"); Identity.new("120",User.new(3,902,V)); Account.new(903,"chefin"); Identity.new("14",User.new(4,903,N)); Identity.new("15",User.find_by(id:3),"anderer")
def code_lauf; eval(CODE); end   # eigene Umgebung, keine gemeinsamen Variablen
def lauf(step,sub,id=""); ENV["GN_STEP"]=step;ENV["GN_SUB"]=sub;ENV["GN_ID"]=id; r,w=IO.pipe; o=$stdout; $stdout=w; begin; code_lauf; rescue SystemExit; rescue => e; $stdout.puts "GNKDL=ex:0"; ensure $stdout=o; w.close; end; r.read[/GNKDL=(\S+)/,1]; end
$n=0;$f=0
def t(a,b,n); $n+=1; unless a==b; $f+=1; puts "FAIL #{n}: #{a} != #{b}"; end; end
t lauf("suche","12"),"da:900","gefunden"; t lauf("suche","13"),"admin:901","admin"; t lauf("loeschen","13","901"),"admin:901","admin nie"; t lauf("suche","14"),"admin:903","Kontakt-Konto"; t lauf("suche","15"),"keins:0","anderer Anbieter"; t lauf("suche","99"),"keins:0","keins"
t lauf("loeschen","12",""),"unklar:0","ohne Nummer nichts"; t lauf("loeschen","12","902"),"unklar:0","falsche Nummer nichts"; t $del,[],"noch nichts"; t lauf("suche","1 OR 1"),"fehler:0","nur Nummern"
ENV["BRICHT"]="1"; t lauf("loeschen","12","900"),"ex:0","Abbruch"; ENV.delete("BRICHT"); t lauf("suche","12"),"keins:0","ohne Merker unsichtbar"; t lauf("suche","12","900"),"da:900","mit Merker weiter"; t lauf("loeschen","12","900"),"fertig:900","zu Ende"; t $del,[900,900],"nur dieses Konto"
t lauf("suche","12","902"),"unklar:0","Merker zeigt auf fremdes Konto"; t User.find_by(id:3).nil?,false,"Name 12 unberuehrt"
puts "kontodienste_mastodon_test: #{$n-$f}/#{$n} ok"; exit($f==0 ? 0 : 1)
