# Podrobný zápisník

Úplný zápisník k projektu [Parcely – okres Jičín](../README.md): všechna rozhodnutí v pořadí,
v jakém vznikala, všechno, co mě po cestě překvapilo, a co bych s více časem udělal jinak.
Zkrácená verze je v README, čísla v [měření](mereni.md).

## Rozhodnutí

**Data stahuji předem, netahám je živě z WFS.**
WFS služba ČÚZK vrátí na jeden dotaz nejvýš 30 000 parcel a území do 10 000 ha. Okres Jičín má
zhruba 88 700 ha, takže už jen kvůli limitu plochy by živé načítání znamenalo nejméně devět
pomalých dotazů a aplikace by při předvádění závisela na dostupnosti cizí služby. ČÚZK přitom nabízí předpřipravené soubory po
katastrálních územích, které aktualizuje jednou denně. Import je opakovatelný příkaz, data se
tedy dají kdykoli obnovit.

**Datová sada: Katastrální parcely – národní rozšíření (CPX), souřadnice ETRS89 (EPSG:4258).**
Základní INSPIRE sada CP obsahuje z popisných údajů jen parcelní číslo a výměru. CPX má navíc druh pozemku a způsob
využití, což jsou pro výkup pozemků podstatné údaje. Variantu v ETRS89 jsem zvolil proto, že
odpadá převod ze S-JTSK; rozdíl mezi ETRS89 a WGS84 je pro zobrazení v mapě zanedbatelný.

**Čisté PHP bez frameworku a bez běhových závislostí.**
Aplikace má pár rout a několik příkazů, framework by přidal víc kódu, než kolik ušetří.
Composer slouží jen pro PHPUnit; aplikace sama načítá třídy vlastním malým PSR-4 autoloaderem.

**SQLite místo databázového serveru.**
Dodává se s PHP, takže aplikaci stačí ke spuštění samotné PHP. Pro prostorové dotazy počítám
s vestavěným modulem R\*Tree.

**XML čtu proudově a rovnou ze ZIPu.**
Soubor pro Jičín má po rozbalení 239 MB, takže ho nenačítám celý. `XMLReader` jím prochází postupně
a každý prvek, který není parcela ani hranice katastrálního území, přeskočí jako celek, aniž by se
díval dovnitř. Teprve parcelu si rozbalí do malého DOM stromu, ze kterého se hodnoty pohodlně
vyberou. Soubor čtu přes `zip://` přímo z archivu, na disk se nic nerozbaluje.

**Import vždy nahradí celé katastrální území v jedné transakci.**
Soubory ČÚZK jsou úplné snímky území, ne změnové dávky. Nejjednodušší správná operace je proto
„smaž území a vlož ho znovu“. Díky transakci je import opakovatelný a když uprostřed selže
(poškozený soubor, plný disk), zůstanou v databázi původní data.

**Geometrii parcely ukládám jako GeoJSON text v jednom sloupci.**
Je čitelná v jakémkoli prohlížeči SQLite, PHP ji umí rychle dekódovat a API ji může vrátit tak,
jak je. Vedle toho je v databázi prostorový index R\*Tree nad obdélníky, které parcely ohraničují.
Generování dlaždic tenhle formát vydržel: dlaždice přiblížení 16 se z něj postaví za 11 ms.

**Stahuju přes `https://` přímo z PHP, bez rozšíření curl, a ptám se serveru, co se změnilo.**
Ke každému staženému souboru si uložím hlavičky `ETag` a `Last-Modified` a příště je pošlu zpět.
Když se soubor nezměnil, server odpoví jen „304 Not Modified“ a nic se nepřenáší. Soubory se
stahují jeden po druhém s krátkou pauzou, ať server ČÚZK zbytečně nezatěžuju.

**API je tenká vrstva: repozitář vrací řádky z databáze, `ParcelApi` z nich skládá JSON.**
Kontrola vstupů a podoba odpovědi jsou na jednom místě, SQL na druhém. Všechny dotazy mají
parametry předané zvlášť, žádný se neskládá z textu od uživatele. Testy volají API stejnou cestou
jako prohlížeč (`App::handle()`), jen nad databází v paměti.

**Rollback žurnál místo režimu WAL.**
Původně jsem v SQLite zapnul režim WAL, aby web mohl číst i během importu. Měření mě opravilo:
detail parcely trval 20 ms, ačkoli samotný dotaz zabere 0,2 ms. Zbytek spolklo zavření spojení,
protože PHP otevírá pro každý požadavek nové a WAL při zavření posledního spojení uklízí své
pomocné soubory. S klasickým žurnálem trvá zavření 0,06 ms. Cena je, že požadavek, který přijde
během zápisu importu, na něj chvíli počká, a import je o něco pomalejší. Import pouštím ručně
a zřídka, kdežto rychlost webu je hlavní požadavek zadání.

**Před prvním importem web žádnou databázi nevytváří.**
Když soubor s databází neexistuje, aplikace si místo něj otevře prázdnou databázi v paměti.
Všechny adresy API pak samy od sebe odpoví „žádná data“ a v kódu kvůli tomu není jediná výjimka.

**Verze dat je čas posledního importu.**
Import u každého území, které změní, zapíše čas. Nejnovější z nich (jen číslice, například
`20261213135629`) vrací `/api/meta` jako verzi dat. Je součástí adresy každé dlaždice i názvu
složky, kde dlaždice leží, takže po novém importu nepoužije staré dlaždice prohlížeč ani server.

**Barvy druhů pozemků jsou v číselníku, ne v JavaScriptu.**
Soubor `resources/land-types.csv` má vedle českého názvu i barvu. Legenda i mapa si je vezmou
z `/api/meta`, takže jsou určené na jediném místě.

**Parcely posílám do mapy jako vektorové dlaždice a stavím je v PHP.**
Jen geometrie parcel čtyř výchozích území má jako GeoJSON 5,7 MiB a celý okres má území 240.
Poslat to prohlížeči najednou by nebylo plynulé nikdy. S dlaždicemi dostane prohlížeč jen to,
co je vidět, a v podrobnosti, která dává při daném přiblížení smysl; vykreslí to grafická karta.
Formát Mapbox Vector Tile je uvnitř protobuf. Dlaždice z něj potřebuje tak málo (celá čísla
a bloky bajtů s délkou), že ho zapisuji vlastní krátkou třídou a aplikace zůstává bez závislostí.

**Dlaždice vzniká v malých krocích a každý krok je samostatná, otestovaná třída.**
Převod souřadnic do dlaždice (`Tile`), ořez na dlaždici (`RingClipper`), zaokrouhlení na celá
čísla, zjednodušení tvaru (`RingSimplifier`), zápis kreslicích příkazů (`GeometryEncoder`)
a složení vrstvy (`TileLayer`); dohromady je skládá `TileBuilder`. Testy používají oba vzorové
příklady ze specifikace formátu a hodnoty souřadnic spočítané zvlášť mimo PHP. Hotovou dlaždici
v testech čte malý dekodér, který s kódem aplikace nesdílí nic.

**Co je v dlaždici při kterém přiblížení.**
Tohle rozhoduje o plynulosti pohledu na celé území. Při oddálení má jeden pixel obrazovky desítky
metrů a většina parcel je menší než pixel; posílat je nemá smysl. Pravidla jsou proto tři:

- Od přiblížení 14 je v dlaždici každá parcela.
- Při menším přiblížení jen parcely, které by na obrazovce zabraly aspoň 4 pixely plochy. Na
  přiblížení 13 má pixel 6,1 m, hranice tedy vychází na 148 m². O každý stupeň dál pokrývá pixel
  čtyřikrát větší plochu a hranice roste s ním: 593 m², 2 374 m², 9 496 m² (přiblížení 10),
  37 983 m² a 151 930 m² (přiblížení 8).
- Hranice katastrálních území jsou v každé dlaždici, takže i nejširší pohled má strukturu.

Čtyři pixely jsem vybral měřením na čtyřech výchozích územích a nad celým okresem jsem je srovnal
s 8 a 2 pixely (tabulky jsou v [měření](mereni.md#celý-okres)). **Zůstávají čtyři.** Se dvěma
pixely vypadá pohled na celý okres skoro stejně, ale první načtení stahuje 1 210 KiB místo 697 KiB
a největší dlaždice má 1 089 KiB místo 603 KiB. S osmi pixely by se na přiblížení 10 vykreslilo
jen 45 % plochy okresu.

Jako vodítko jsem si dal, že dlaždice nemá mít před kompresí víc než zhruba 500 KiB. Čtyři
dlaždice z 12 498 ho přesahují (506 až 603 KiB, na přiblíženích 10 a 11) a nechávám je tak:
v prohlížeči se to změřit nedalo, dlaždice byly připravené stejně rychle a žádná dlouhá úloha
se neobjevila. Dostat je pod 500 KiB by šlo jen hrubším zjednodušením tvarů, a to těsně (497 KiB).

**Tvary zjednodušuji o jednu jednotku dlaždice, tedy o osminu pixelu.**
Dlaždice má 4096 × 4096 jednotek a na obrazovce 512 pixelů. Bod, jehož vypuštění posune hranici
o méně než jednu jednotku, není vidět. Na přiblížení 10 to zmenšilo dlaždice o 43 %, na 12
o 26 %, na 14 o 13 %. Dvojnásobná tolerance už ubrala jen dalších 4 až 10 %, proto zůstávám u jedné
jednotky. Poslední přiblížení (16) nezjednodušuji vůbec, protože tyhle dlaždice mapa při dalším
přibližování zvětšuje; jedna jednotka je tam necelých 10 cm.

**Dlaždici ořezávám s okrajem 64 jednotek.**
Jednoduchý ořez (Sutherland–Hodgman) spojí rozříznutý tvar podél hrany, kterou řezal. Pro výplň
je to správně, ale obrys by tam ukázal hranici, která neexistuje. S okrajem 8 pixelů za hranou
dlaždice leží tyhle spoje mimo viditelnou část.

**Hotové dlaždice leží na disku ve složce pojmenované verzí dat.**
`var/tiles/<verze dat>/<přiblížení>/<x>/<y>.mvt.gz`, už zkomprimované tak, jak se posílají.
Import, který něco změní, znamená novou verzi, a tedy novou prázdnou složku: starou dlaždici
aplikace nemůže poslat ani omylem. Import staré složky navíc smaže. Prázdná dlaždice se ukládá
jako soubor nulové délky a odpovídá se na ni „204 No Content“; zjistit, že je prázdná, stojí
stejný dotaz do databáze jako postavit plnou. Stejná verze je i v adrese dlaždice, takže si ji
prohlížeč smí nechat natrvalo.

**Hotovou dlaždici posílám dřív, než se sestaví zbytek aplikace.**
Pohled na mapu je asi dvacet dlaždic a vestavěný server PHP je vyřizuje jednu po druhé. Na
dlaždici, která už je na disku, není potřeba router, databáze ani stavění. `public/index.php`
se proto nejdřív zeptá třídy `CachedTileEndpoint` a teprve když ta neodpoví, sestaví aplikaci.
Naměřeno: 1,2 ms místo 3,3 ms na dlaždici.

**Třídy načítá aplikace vždy vlastním autoloaderem, ne autoloaderem Composeru.**
K tomuhle mě dovedlo měření, viz „Co mě překvapilo“.

**Mapu kreslí MapLibre GL JS, uložená přímo v repozitáři.**
Je to otevřená knihovna, která umí vektorové dlaždice kreslit grafickou kartou. Vzal jsem aktuální
stabilní verzi 6.22.0 a uložil ji do `public/vendor/`, takže aplikace za běhu nesahá na žádné CDN.
Kontrolní součet staženého balíčku jsem porovnal s tím, který uvádí registr npm. Zdrojové mapy
a vývojové sestavení jsem vynechal, mají dohromady 21 MB; ze dvou souborů knihovny jsem proto
odstranil řádek, který na zdrojovou mapu odkazuje. Jinak jsou soubory beze změny.

**JavaScript bez sestavovacího kroku.**
Stránka je složená z malých modulů, které si prohlížeč načte sám (`<script type="module">`):
`app.js` stránku spustí, `map.js` popisuje, co a jak se kreslí, `panel.js`, `legend.js`
a `filter.js` jsou panel, legenda a filtr, `api.js` mluví s PHP, `format.js` formátuje čísla
a data česky. Žádný npm, žádný bundler.

**Zvýraznění nepřekresluje dlaždice.**
MapLibre umí k prvku mapy podle jeho identifikátoru připsat poznámku („feature state“) a vrstva
si ji při kreslení přečte. Najetí myší je tedy levné volání a žádná dlaždice se znovu nestahuje
ani nezpracovává. Identifikátor prvku v dlaždici je číslo parcely, takže parcela rozříznutá
hranicí dlaždic má v obou dlaždicích stejný a zvýrazní se celá.

**Co má být plynulé, musí být hodnota celé vrstvy, nebo si to animuji sám.**
MapLibre plynule mění jen hodnoty, které platí pro celou vrstvu; změnu poznámky u jedné parcely
provede skokem. Zvýraznění pod myší si proto držím jako číslo od 0 do 1 a malý pomocník
(`fade.js`) ho s každým snímkem posune; cesta z jednoho konce na druhý trvá 150 ms. Při rychlém
pohybu myši tak parcely za kurzorem dohasínají a nic neproblikne. Vybranou parcelu naopak kreslím
ve vlastní vrstvě z tvaru, který vrátilo API. Krytí ostatních parcel pak nezávisí na žádné
jednotlivé parcele, je to hodnota celé vrstvy, a jejich zblednutí při výběru animuje MapLibre
sám. Stejně funguje přehled okresu: přes všechna území leží bílý závoj, jehož sílu mění MapLibre,
a území pod myší z něj vyjímá jeho vlastní číslo od 0 do 1. Vedlejší účinek: vybraná parcela se
ukáže až s odpovědí API, ne hned při kliknutí, a při oddálení má přesný tvar, ne zjednodušený
tvar z dlaždice.

**Názvy katastrálních území nejsou v dlaždicích, ale v API.**
Obrys území přichází rozřezaný do dlaždic, popisek vzatý z dlaždic by se opakoval v každé z nich.
`/api/units` proto ke každému území vrací jeden bod pro název: těžiště největšího kusu jeho
obrysu. Těžiště hodně prohnutého tvaru může ležet mimo něj; u čtyř výchozích území leží uvnitř
a pro popisek to stačí. Bod se počítá jednou, při importu území, a ukládá se k jeho statistikám.

Při pohledu na celý okres se 240 názvů na obrazovku nevejde a mapa si z nich vybírala náhodně.
Teď umisťuje nejdřív názvy největších území, při oddálení kolem každého nechává víc místa
a písmo je o něco menší. Názvů je tak vidět méně, ale jsou to ty, podle kterých se dá orientovat.

**Písmo popisků se nestahuje.**
Mapové styly obvykle odkazují na server s písmy. Když ve stylu taková adresa není, MapLibre
kreslí text písmem z počítače. Proto mapa kromě podkladu nepotřebuje z internetu nic.

**Podklad je rastrová mapa OpenStreetMap a parcely jsou nad ní průsvitné.**
Při oddálení jsou parcely krytější, aby bylo vidět, jak se v krajině střídají druhy pozemků;
při přiblížení průhlednější, aby pod nimi zůstaly čitelné ulice a domy. Vybraná parcela je žlutá
s černým obrysem, protože žlutou žádný druh pozemku nepoužívá.

**Mapa se ptá jen na dlaždice naimportovaného území.**
Zdroj dlaždic má nastavený rozsah dat z `/api/meta`. Za jeho hranicí se prohlížeč na nic neptá
a vestavěný server PHP, který vyřizuje jeden požadavek po druhém, nedělá zbytečnou práci.

**Filtr počítá prohlížeč, součet za okres PHP.**
Každá parcela má v dlaždici výměru a druh pozemku. Filtr (nejmenší výměra a druhy pozemků) proto
mapa uplatní sama na dlaždicích, které už má: nic se nestahuje znovu a obraz se změní hned. Mapa
ale drží jen dlaždice právě zobrazeného výřezu, takže na otázku „kolik parcel v celém okrese
tomu odpovídá“ odpovědět neumí. Tu pokládá PHP adrese `/api/parcels/summary`.

Dotaz v PHP je jeden a pevný: počty a výměry po druzích pozemků pro danou nejmenší výměru.
Vybrané druhy sečte až PHP, takže se SQL nikdy neskládá z toho, co přišlo v požadavku. Potřebuje
index nad dvojicí (druh pozemku, výměra): bez něj musel číst řádky parcel i s geometrií.

Vestavěný server PHP vyřizuje jeden požadavek po druhém. Stránka se proto na součet zeptá až ve
chvíli, kdy se ovladače 250 ms nepohnuly, novější změna starší dotaz zruší a při zavřeném
filtru se neptá vůbec. Posuvník má devět pevných zastávek (bez omezení, 500 m², 1 000 m²,
2 500 m², 5 000 m², 1 ha, 2 ha, 5 ha, 10 ha); plynulá stupnice by při výměrách od pár metrů po
desítky hektarů byla na většině své délky k ničemu.

Filtr je i v adrese stránky (`?minArea=5000&landTypes=ArableGround,Forest`), vedle polohy mapy,
kterou si za `#` spravuje MapLibre. Při oddálení se filtr skládá s pravidlem dlaždic: parcely,
které v dlaždici nejsou, nezobrazí žádný filtr.

**Letecký snímek se načítá živě ze služby ČÚZK.**
Parcely jsou stažené předem, protože jich je čtvrt milionu a služba je vydává po malých dávkách.
U leteckých snímků je to naopak: ČÚZK je nabízí jako hotové dlaždice ve stejném kladu, jaký
používá OpenStreetMap, a stahovat si předem snímky celého okresu by znamenalo gigabajty dat.
Přepínač „Mapa / Letecká“ proto jen vymění zdroj podkladových dlaždic. Dokud je vybraná mapa,
na server ČÚZK nejde jediný dotaz.

Než jsem službu použil, ověřil jsem si tohle:

- Popis služby na jejím serveru (`…/ORTOFOTO_WM/MapServer?f=pjson`): veřejná dlaždicová služba
  v souřadnicovém systému Web Mercator, dlaždice 256 × 256 pixelů, jako autorská práva uvádí
  „© ČÚZK“.
- Metadatový záznam služby v Národním geoportálu (`CZ-CUZK-AGS-ORTOFOTO-MERCATOR`): veřejný
  přístup bez omezení, jako podmínky užití odkazuje na dokument „Zásady užívání dat a služeb
  Zeměměřického úřadu“.
- Ten dokument (z 23. 3. 2026, č. j. ZÚ-01256/2026-13310) jsem přečetl celý. Ortofoto České
  republiky je od 1. 7. 2023 poskytované bezplatně jako otevřená data (bod 1.2) a síťové služby
  nad prostorovými daty jsou bezúplatné; úřad jen může technicky zabránit tomu, kdo je
  nepřiměřeně přetěžuje (bod 7.3). Prohlížení mapy jedním člověkem takové přetěžování není.
- Adresu dlaždice a nejhlubší přiblížení jsem vyzkoušel šesti dotazy na jednu dlaždici nad
  Jičínem: adresa má tvar `tile/{přiblížení}/{řádek}/{sloupec}`, dlaždice jsou JPEG, na
  přiblížení 20 ještě existují a na přiblížení 21 server odpoví 404. Server posílá hlavičku,
  která dovoluje načítat dlaždice z jiné stránky, a nechává je prohlížeči uložit na den.

Stránku „Podmínky poskytování prostorových dat ČÚZK“ se mi tehdy otevřít nepodařilo (spojení
pokaždé spadlo). Při závěrečné kontrole 13. 12. 2026 už ano, viz další rozhodnutí.

Na snímku jsou parcely kreslené jinak než na mapě: výplň je jen lehký barevný nádech, hranice
jsou bílé a vybraná parcela má žlutý obrys. Tmavé hranice se na fotografii polí a střech ztrácely
a sytá výplň zakrývala to, kvůli čemu si snímek člověk zapíná.

**Zdroj dat uvádím tak, jak to žádají podmínky ČÚZK.**
Podmínky poskytování prostorových dat ČÚZK (poslední aktualizace 30. 6. 2023) říkají, že ČÚZK
poskytuje prostorová data z kategorie otevřených dat bezúplatně pod licencí Creative Commons
CC BY 4.0. Mezi otevřená data řadí prostorová data publikovaná podle INSPIRE jako soubory GML,
což jsou moje parcely, i ortofota České republiky. Kdo data používá, má v prohlížecí aplikaci
uvést zdroj ve tvaru „ČÚZK, [rok]“, kde rok říká, jak aktuální data jsou, zpřístupnit podmínky
odkazem a u upraveného díla popsat úpravu. V rohu mapy je proto „Parcely: ČÚZK, 2026 (CC BY 4.0,
upraveno)“ s odkazem na podmínky i na licenci a u leteckých snímků totéž bez slova „upraveno“;
popis úprav je v README v části „Zdroje dat, licence a cizí kód“. Původně tam bylo jen „© ČÚZK“.

**Při oddálení mapa ukazuje přehled okresu, ne parcely.**
Když je na obrazovce celý okres, připadá na jeden pixel zhruba 50 metrů. Většina parcel je menší
a ty větší dohromady říkají jen „tady jsou pole a tady lesy“, což ukáže i podkladová mapa. Kdo
kupuje půdu, se ale při pohledu na okres ptá jinak: kde vůbec hledat. Proto mapa při oddálení
vybarví celá katastrální území podle jednoho ze dvou ukazatelů:

- **Podíl orné půdy**: výměra parcel s druhem pozemku „orná půda“ dělená výměrou všech parcel
  území. V okrese je to od 2,3 % do 88,9 %, polovina území má přes 55 %.
- **Typická velikost parcely orné půdy**: medián výměry parcel orné půdy v území, tedy hodnota,
  pod kterou je polovina těch parcel a nad kterou druhá polovina. Medián a ne průměr proto, že
  pár velkých lánů průměr vytáhne daleko nad to, co člověk v území opravdu potká: v k. ú. Jičín
  je medián 889 m², průměr 3 502 m². Malý medián znamená rozdrobené parcely. V okrese je medián
  od 672 m² do 1,5 ha.

Oba ukazatele jsou spočítané jen z otevřených dat katastru. Parcela není totéž co pole: jedno
pole v krajině se často skládá z mnoha parcel různých vlastníků, a právě to druhý ukazatel
ukazuje.

**Barvy přehledu říkají pořadí, ne absolutní hodnotu.**
Území jsou podle ukazatele rozdělená do pěti tříd tak, aby v každé bylo zhruba stejně území
(kvantily, v okrese 44 až 50 území na třídu). Při stejně širokých třídách by pár neobvyklých
území zabralo celé třídy pro sebe a zbytek okresu by splynul do jedné barvy. Hranice tříd
zaokrouhluji (na celá procenta, na stovky metrů čtverečních) a území třídím až podle
zaokrouhlených hranic, takže legenda přesně odpovídá tomu, co je na mapě.

Každý ukazatel má stupnici jedné barvy od světlé (málo) po tmavou (hodně), jeden oranžovou
a druhý modrou, aby bylo na první pohled poznat, který je zapnutý. Stupnice jsem si nechal
zkontrolovat skriptem: světlost musí krok za krokem klesat a nejsvětlejší stupeň musí být
ještě rozeznatelný od bílé. První oranžová stupnice tím neprošla a vyměnil jsem ji.

**Statistiky území se počítají při importu, ne při požadavku.**
Počty a výměry podle druhu pozemku sečte SQLite jedním dotazem nad parcelami území, medián
vezme PHP ze seřazených výměr (SQLite funkci pro medián nemá). Výsledek se uloží do dvou malých
tabulek ve stejné transakci, ve které se vyměňují parcely území: databáze tak nikdy neobsahuje
nové parcely se starými čísly. `/api/units` pak jen přečte 240 krátkých řádků.

Statistiky mají vlastní tabulky a nejsou to další sloupce tabulky území schválně. Ta má v každém
řádku dlouhý text obrysu a SQLite ho musí přeskočit, aby se dostala ke sloupci za ním (viz
„Co mě překvapilo“).

**Přehled a parcely se prolínají ve stylu mapy, ne JavaScriptem.**
Průhlednost vrstvy přehledu i vrstvy parcel je výraz závislý na přiblížení: přehled je plný
do přiblížení 10,5 a na přiblížení 12 zmizí, parcely naopak. MapLibre výraz vyhodnocuje při
každém snímku, takže prolnutí sleduje kolečko myši plynule a žádný můj kód u toho neběží.
Pod přiblížením 10,5 se vrstva parcel nekreslí vůbec.

Dlaždice se kvůli přehledu neměnily. Vrstva `units` v nich už byla, obrysy území jsou v ní jako
plochy a identifikátorem je kód území, takže je šlo vybarvit i zvýrazňovat stejně jako parcely.
Každý ukazatel má vlastní vrstvu a při přepnutí si obě vymění průhlednost. Tu MapLibre umí
plynule animovat; změna barvy uvnitř jedné vrstvy by skočila.

V polovině prolnutí (přiblížení 11,25) si přehled a parcely předají i myš a legendu: pod ní myš
ukazuje na celá území a legenda vysvětluje ukazatel, nad ní patří obojí parcelám. Kliknutí na
území mapu přiblíží tak, aby se území vešlo na obrazovku, nejméně ale na přiblížení 12, kde už
je přehled pryč.

Nevýhoda: protože jsou území a parcely ve stejných dlaždicích, stáhne prohlížeč pro pohled na
okres i parcely, které přehled zakrývá (čísla jsou v měření). Samostatná sada dlaždic jen
s územími by první načtení zmenšila; nechal jsem to být a je to mezi náměty na konci tohoto
souboru („Co bych s více časem udělal jinak“).

## Co mě překvapilo

- Soubor CPX pro jediné katastrální území Jičín má 7,5 MB v ZIPu, ale 239 MB po rozbalení.
  Parcel je v něm 12 307; většinu objemu tvoří jiné prvky (71 646 hranic parcel, 28 555 prvků
  vnitřní kresby). Soubor se proto nesmí načítat celý do paměti, je potřeba proudový parser.
- Souřadnice v souborech EPSG:4258 jsou v pořadí zeměpisná šířka, délka – opačně, než čeká
  většina mapových knihoven.
- Okres Jičín tvoří 240 katastrálních území ve 111 obcích.
- Přeskakování nepotřebných prvků funguje líp, než jsem čekal: celý 239MB soubor Jičína se
  přečte za 2,5 sekundy a paměť přitom nepřekročí 4 MiB.
- Katastrální území a obec nejsou totéž. Čtyři importovaná území patří jen do tří obcí: Robousy
  jsou samostatné katastrální území, ale parcely v něm patří pod obec Jičín. Obec si proto ukládám
  u každé parcely zvlášť.
- Soubory na serveru ČÚZK nemají všechny stejné datum. Dne 13. 12. 2026 měl soubor Holína datum
  poslední změny 2. 12., Robous 9. 12. a Jičína a Valdic 11. 12. Nepřegenerovávají se tedy všechny
  každý den a podmíněné stahování se vyplatí.
- V parcele jsou i souřadnice, které nejsou jejím tvarem (šipka k parcelnímu číslu v mapě).
  Kdybych v prvku parcely hledal všechny seznamy souřadnic, dostal bych špatnou geometrii. Čtu proto
  jen tu, která je přímo v `cp:geometry`.
- `XMLReader` při poškozeném souboru vypíše varování PHP, i když jsou chyby knihovny libxml
  přepnuté na „jen sbírat“. Přišel jsem na to až testem s useknutým souborem.
- PHPUnit vyžaduje rozšíření `mbstring`, které na čerstvé instalaci PHP ve Windows není zapnuté.
  Aplikace sama ho nepotřebuje. `doctor` ho proto vede jako nepovinné.
- Režim WAL v SQLite stál každý webový požadavek nejméně 11 ms navíc, a to při zavírání spojení,
  kde bych zdržení nehledal. Přišel jsem na to jen proto, že jsem dobu odpovědi změřil a porovnal
  s adresou, která na databázi nesahá.
- Prostorový index R\*Tree ukládá čísla s menší přesností, takže ohraničující obdélník parcely
  z něj vycházel jako `15.378210067749023`. V API ho zaokrouhluji na sedm desetinných míst,
  stejně jako jsou zdrojová data.
- Vestavěný server PHP spuštěný jako `localhost:8080` u mě poslouchal jen na IPv6. Adresa
  `http://localhost:8080` funguje, `http://127.0.0.1:8080` neodpovídala.
- Odkaz do Nahlížení do KN nejde ověřit skriptem: server spojení od programu bez prohlížeče
  ukončí. V prohlížeči ale funguje a otevře přímo stránku parcely (parcelní číslo, obec,
  katastrální území, číslo LV, výměra, druh pozemku, budova). Údaje o vlastníkovi jsou až za
  přihlášením nebo za CAPTCHA.
- Každý požadavek trval kolem 7 ms, i ten, který nic nedělá. Statický soubor, který projde
  stejným `index.php`, přitom trval necelou 1 ms. Rozdíl dělal autoloader Composeru: když
  existuje složka `vendor/` (tedy po `composer install` kvůli testům), načítal se při každém
  požadavku a PHP pokaždé znovu překládalo jeho mapu tříd a soubor s funkcemi PHPUnitu, celkem
  5,5 ms. Aplikace ho nepotřebuje, PHPUnit si ho načte sám. Po změně trvá `/api/health` 1 ms
  a detail parcely 2,7 ms.
- Bez opcache stojí každý načtený soubor s třídou 0,13 až 0,34 ms. Aplikace proto skládá objekty
  až pro tu cestu, která je potřebuje.
- Dotaz do prostorového indexu R\*Tree nejdřív nevracel nic a nehlásil žádnou chybu. PDO posílá
  čísla do SQLite jako text; běžný sloupec si je převede zpět, sloupce R\*Tree ne, a SQLite řadí
  jakýkoli text nad jakékoli číslo. Pomohlo přetypování přímo v dotazu (`CAST(? AS REAL)`).
- Komprese gzip zmenší dlaždici jen asi o třetinu (největší z 260 na 177 KiB). Geometrie
  zapsaná jako malé kroky mezi body je úsporná už sama. Nejvyšší stupeň komprese byl proti
  výchozímu lepší o 0,2 % a 2,5× pomalejší, používám výchozí.
- Vestavěný server PHP se občas na 10 až 25 ms zadrhne, a to u jakéhokoli požadavku včetně
  statického souboru, který se k mému kódu vůbec nedostane. Příčinu jsem nenašel. Typická
  hotová dlaždice trvá 1,2 ms, ale kvůli těm prodlevám je 95 % požadavků „do 13 ms“.
- Formát dlaždic nejdřív ověřovaly jen moje vlastní testy (včetně dvou příkladů ze specifikace).
  Později jsem tři hotové dlaždice přečetl referenčním dekodérem `@mapbox/vector-tile` a MapLibre
  je kreslí, takže formát sedí.
- MapLibre od verze 6 už nevydává soubor pro obyčejnou značku `<script>`, jen moduly (`.mjs`),
  a svůj worker si načítá sama ze stejné složky. Prohlížeč modul odmítne, když ho server pošle
  se špatným typem obsahu, tak jsem si ve zdrojovém kódu PHP ověřil, že vestavěný server posílá
  `.mjs` jako JavaScript ve verzích 8.2, 8.3 i 8.4.
- Vestavěný server PHP vypisuje do terminálu jen soubory, které pošle sám. Požadavky, které
  vyřídí `index.php` (API a dlaždice), v jeho výpisu nejsou. Počty a časy dlaždic jsem proto
  měřil z prohlížeče.
- Chrome si sám řekne o `/favicon.ico` a chybějící soubor zapíše do konzole jako chybu. Stránka
  má proto vlastní malou ikonu.
- Chrome spuštěný bez okna (headless) kreslil mapu skutečnou grafickou kartou. Díky tomu šla
  mapa zkoušet a měřit skriptem, včetně snímků obrazovky.
- Parcel v okrese je 271 688. Podle velikosti souborů jsem čekal řádově 250 000.
- Celý okres se kreslí snáz než samotné město. Pole a lesy jsou velké, takže pravidlo 4 pixelů
  na přiblížení 10 vykreslí 62 % plochy okresu, kdežto u čtyř území kolem Jičína jen 45 %.
- Strop 500 KiB na dlaždici pravidlo 4 pixelů v okrese těsně nedrží: čtyři dlaždice na
  přiblíženích 10 a 11 mají 506 až 603 KiB. V prohlížeči to na mém počítači poznat nebylo.
- `/api/units` trvalo nad celým okresem 99 ms. Obrysy 240 území mají dohromady 2,6 MiB textu
  a kvůli bodu pro název se při každém požadavku všechny dekódovaly (65 ms) a počítalo se jejich
  těžiště (28 ms). Správné místo pro ten výpočet je import; přesunul jsem ho tam spolu se
  statistikami pro přehled okresu a požadavek teď trvá 7 ms.
- První výpočet statistik pro celý okres trval 66 sekund místo zlomku sekundy. Dotaz „výměry
  parcel orné půdy v tomhle území, seřazené“ si SQLite vyřídila z indexu pro filtr (druh
  pozemku, výměra): ten je správně seřazený, jenže vede přes ornou půdu celého okresu, a to
  240krát. Když jsem v dotazu jmenoval index podle území, klesl výpočet na 0,5 s.
- Obrys parcely pod myší jsem nejdřív kreslil od přiblížení 12, kde se parcely objevují. Dlaždice
  pohledu na přiblížení 12,3 pak byly připravené za 797 a 903 ms; před změnou to bylo 223
  a 443 ms. Vrstva s čarami totiž znamená, že MapLibre pro každou parcelu v dlaždici připraví
  i geometrii čar, ať se nakonec nakreslí jediná. Obrys proto začíná až na přiblížení 14, kde
  parcely hranice stejně mají a geometrie čar už existuje; níž parcelu pod myší jen zesvětlím,
  k čemuž stačí geometrie výplně. Po úpravě byly dlaždice téhož pohledu připravené za 432 až
  495 ms (osm měření).
- `/api/meta` trvá 19,5 ms, ačkoli jen sčítá 240 řádků. Sloupec s časem importu je v tabulce
  až za obrysem a SQLite musí u každého řádku dlouhý obrys přeskočit; zjištění verze dat tak
  stojí 5 ms a souhrn dalších 5 až 7 ms. Hotových dlaždic se to netýká, ty se posílají dřív,
  než se databáze otevře.

## Co bych s více časem udělal jinak

Čtyři hlavní body jsou v [README](../README.md#co-bych-s-více-časem-udělal-jinak): vlastníci,
automatické aktualizace, nasazení na server a slučování sousedních parcel při oddálení.
Podrobněji k serveru a další náměty:

- **Skutečný webový server místo vývojového.** Vestavěný server PHP vyřizuje jeden požadavek po
  druhém, statické soubory nekomprimuje (samotná MapLibre má 1,7 MB) a bez opcache překládá
  každý soubor PHP při každém požadavku znovu. Pro provoz bych použil běžný webový server
  s opcache a kompresí; hotové dlaždice by pak mohl posílat rovnou on, bez PHP.
- **Dlaždice jen s územími pro první pohled.** Pohled na celý okres stáhne 697 KiB dlaždic
  i s parcelami, které přehled okresu zakrývá. Malá samostatná sada dlaždic jen s hranicemi území
  by první načtení zmenšila.
- **PostGIS pro větší území.** Okresu SQLite stačí. Pro kraj nebo celou republiku bych přešel na
  PostGIS, která umí dlaždice stavět sama a tvary slučovat a zjednodušovat.
- **Testy JavaScriptu.** PHP má 263 testů, JavaScript žádný; mapu jsem zkoušel skriptem
  v prohlížeči a ručně. Aspoň funkce bez mapy (třídy přehledu, formátování, filtr) by si testy
  zasloužily.
