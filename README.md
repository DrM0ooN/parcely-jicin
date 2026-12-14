# Parcely – okres Jičín

Webová mapa parcel okresu Jičín nad otevřenými daty ČÚZK. Po kliknutí na parcelu se zobrazí
informace o ní. Backend je v čistém PHP bez frameworku, data jsou v SQLite.

| Přehled okresu | Kliknutá parcela | Letecký snímek |
|---|---|---|
| [![Katastrální území okresu vybarvená podle podílu orné půdy](docs/prehled-okresu.jpg)](docs/prehled-okresu.jpg) | [![Vybraná parcela a panel s údaji o ní](docs/detail-parcely.jpg)](docs/detail-parcely.jpg) | [![Parcely nad leteckým snímkem](docs/letecky-snimek.jpg)](docs/letecky-snimek.jpg) |
| Celý okres: území podle podílu orné půdy, pod myší kartička území | Parcela po kliknutí: mapa k ní přiletí a vpravo ukáže údaje | Stejné parcely nad Ortofotem ČR |

> **Stav:** hotovo. Import dat z ČÚZK, JSON API, vektorové dlaždice stavěné v PHP a mapa
> v prohlížeči, vyzkoušené a změřené nad celým okresem (240 katastrálních území, 271 688 parcel).
> Nad rámec zadání: celý okres místo čtyř území, filtr, letecký snímek a přehled okresu.

**Obsah:** [Požadavky](#požadavky) · [Instalace](#instalace) · [Import dat](#import-dat) ·
[Dlaždice mapy](#dlaždice-mapy) · [Spuštění](#spuštění) · [Mapa](#mapa) ·
[Zdroje dat, licence a cizí kód](#zdroje-dat-licence-a-cizí-kód) · [API](#api) ·
[Struktura projektu](#struktura-projektu) · [Testy](#testy) · [Zápisník](#zápisník):
[hlavní rozhodnutí](#hlavní-rozhodnutí), [co mě překvapilo](#co-mě-překvapilo),
[co bych s více časem udělal jinak](#co-bych-s-více-časem-udělal-jinak),
[jak jsem používal AI](#jak-jsem-používal-ai), [kolik času to zabralo](#kolik-času-to-zabralo)
a [výkon ve zkratce](#výkon-ve-zkratce). Podrobně: [úplný zápisník](docs/zapisnik.md) a
[všechna měření](docs/mereni.md).

## Požadavky

- **PHP 8.2 nebo novější** s rozšířeními `pdo_sqlite`, `xmlreader`, `zip`, `zlib` a `openssl`.
- Aktuální Chrome nebo Firefox a připojení k internetu pro podkladovou mapu.
- Nic dalšího: žádný databázový server, žádný Docker, žádný Node. Jen pro spuštění testů je potřeba Composer
  a rozšíření `mbstring` (vyžaduje ho PHPUnit, aplikace sama ne).

## Instalace

```
git clone https://github.com/DrM0ooN/parcely-jicin.git
cd parcely-jicin
php bin/console doctor
```

Nic se neinstaluje, aplikace nemá žádné závislosti. `doctor` jen ověří, že PHP má všechna
potřebná rozšíření, a vypíše, co případně chybí.

### Windows

Oficiální sestavení PHP pro Windows nemá po instalaci žádný `php.ini`, takže potřebná rozšíření
jsou na disku, ale nenačtou se. `doctor` to pozná a umí to opravit:

```
winget install PHP.PHP.8.4
php bin/console doctor --fix-ini
php bin/console doctor
```

`--fix-ini` vytvoří `php.ini` z přibalené šablony `php.ini-development` a zapne v něm jen chybějící
rozšíření, včetně `mbstring` pro testy. Existující `php.ini` před úpravou zazálohuje.

## Import dat

Parcely se stahují z ČÚZK předem a ukládají do SQLite databáze `var/parcels.sqlite`:

```
php bin/console import
```

Bez parametrů se naimportuje katastrální území Jičín a tři sousední: Holín, Valdice a Robousy.
Další možnosti:

| Příkaz | Co udělá |
|---|---|
| `php bin/console import --units=659541,641243` | jen vyjmenovaná území; kódy jsou v `resources/cadastral-units.csv` |
| `php bin/console import --all` | celý okres, všech 240 katastrálních území |
| `php bin/console import --force` | stáhne a naimportuje znovu, i když se na serveru nic nezměnilo |

Čtyři výchozí území jsou 10 MB dat a 17 577 parcel a u mě se stáhla a naimportovala za 7 až
9 sekund.
Celý okres je 151 MB a 271 688 parcel a trval asi 4 minuty.

Pro každé území příkaz vypíše jeden řádek: kód, název, počet parcel, čas a co se stalo:

- `downloaded` – soubor se stáhl a naimportoval,
- `cached` – soubor na disku byl aktuální, jen se naimportoval do databáze,
- `unchanged` – aktuální je soubor i databáze, nedělalo se nic.

Když některé území selže (třeba kvůli výpadku sítě), příkaz to vypíše, pokračuje dalšími a skončí
s návratovým kódem 1. Import jde spouštět opakovaně: stažené soubory zůstávají ve `var/downloads/`
a při dalším spuštění se příkaz serveru jen zeptá, jestli se změnily. Kdo chce začít úplně od
začátku, smaže obsah složky `var/`.

Výstup v terminálu je schválně bez diakritiky (`Jicin`), protože konzole ve Windows standardně
neumí UTF-8.

Import zároveň pro každé území spočítá a uloží statistiky, ze kterých mapa kreslí přehled okresu
(kolik má území které půdy a jak velká je jeho typická parcela orné půdy). Databázi
naimportovanou dřív, než statistiky existovaly, doplní bez jakéhokoli stahování příkaz

```
php bin/console stats:build
```

Dokud statistiky chybějí, mapa funguje, jen bez přehledu okresu.

Za proxy stačí nastavit proměnnou prostředí `HTTPS_PROXY` ve tvaru `http://server:port`. Import přes
HTTP proxy je vyzkoušený na Linuxu s PHP 8.3.

## Dlaždice mapy

Mapa nedostává všechny parcely najednou, ale po čtvercových výřezech, dlaždicích, ve formátu
Mapbox Vector Tile. Staví je PHP z databáze. Aby web při prohlížení jen četl hotové soubory,
připraví se dlaždice předem:

```
php bin/console tiles:build
```

Příkaz projde celé naimportované území pro přiblížení 8 až 16 a dlaždice uloží do `var/tiles/`.
Pro čtyři výchozí území je to 537 dlaždic a 8 až 10 sekund, pro celý okres 12 498 dlaždic
(56 MiB) a necelých 4,5 minuty.
Pro každé přiblížení vypíše počet dlaždic, kolik z nich je prázdných, velikost před kompresí
a po ní, největší dlaždici a čas; na konci pět největších dlaždic. Když jedno přiblížení trvá
déle, zhruba každých deset sekund připíše, kolik dlaždic z kolika už má. Dlaždice, které už hotové
jsou, přeskočí. S `--force` je postaví znovu, což je potřeba po změně pravidel
v `src/Tiles/ZoomPolicy.php`.

Po importu, který data změnil, se příkaz pouští znovu: import dlaždice ze starých dat smaže.
Krok jde i vynechat. Chybějící dlaždici web postaví při prvním požadavku a uloží si ji, jen je
pak první zobrazení každého místa pomalejší (čísla jsou v [měření](docs/mereni.md)).

Limit paměti PHP není potřeba zvedat: příkaz si na čtyřech územích vystačil se 4 MiB a nad
celým okresem s 8 MiB.

## Spuštění

Celý postup od čistého stažení repozitáře:

```
php bin/console doctor
php bin/console import
php bin/console tiles:build
php -S localhost:8080 -t public public/index.php
```

Aplikace pak běží na <http://localhost:8080>. Otevírejte právě tuhle adresu, ne `http://127.0.0.1:8080`:
server spuštěný jako `localhost` u mě poslouchal jen na IPv6 a na `127.0.0.1` neodpovídal.
Server se zastaví klávesami Ctrl+C.

Pro celý okres se místo druhého řádku pustí `php bin/console import --all`, zbytek je stejný.

Tenhle postup jsem na závěr prošel na čistém klonu repozitáře se čtyřmi výchozími územími:
`doctor`, `import` (9,3 s), `tiles:build` (8,2 s), server a stránka v Chrome, pak
`composer install` a testy.

## Mapa

Po spuštění se mapa otevře nad vším, co je naimportované. Se čtyřmi výchozími územími jsou to
rovnou parcely; přehled okresu se ukáže po oddálení, nebo hned, když je naimportovaný celý okres.

- **Přehled okresu.** Dokud je na obrazovce celý okres, mapa místo parcel vybarví celá katastrální
  území podle jednoho ukazatele. V legendě vlevo dole se volí mezi dvěma: „Podíl orné půdy“
  a „Typická velikost parcely orné půdy“ (co přesně znamenají, je v [podrobném zápisníku](docs/zapisnik.md)). Území pod myší si
  nechá plnou barvu a dostane výrazný obrys, ostatní trochu vyblednou, a kartička u myši ukáže
  jeho název, počet parcel a oba ukazatele. Kliknutí na území k němu mapu přiblíží.
- Při přibližování se přehled mezi přiblížením 10,5 a 12 plynule rozplyne a objeví se parcely;
  při oddalování naopak. Zaškrtávátko **Přehled okresu** vlevo nahoře přehled vypne a mapa pak
  ukazuje parcely na všech přiblíženích.
- Parcely jsou obarvené podle druhu pozemku; barvy vysvětluje legenda vlevo dole (jde sbalit).
- Kolečkem myši nebo tlačítky vlevo nahoře se přibližuje. Do přiblížení 13 jsou vidět jen větší
  parcely, od přiblížení 14 všechny i s hranicemi. Legenda na to upozorňuje.
- Parcela pod myší dostane výrazný obrys (na mapě tmavý, na leteckém snímku bílý) a silněji se
  vykreslí i hranice katastrálního území, ve kterém leží; nic dalšího se nemění, aby mapa pod
  myší netmavla. Kliknutí parcelu vybere (žlutě, ostatní parcely přitom trochu zblednou, dokud
  se panel nezavře) a vpravo otevře panel: parcelní číslo,
  katastrální území, obec, výměra, druh pozemku, způsob využití, budova, datum poslední změny
  a odkaz do Nahlížení do KN. Panel zavře křížek, klávesa Esc nebo kliknutí mimo parcely.
  Když je kliknutá parcela na obrazovce malá, mapa k ní plynule přiletí (nejvýš na přiblížení 18)
  a nechá ji vedle panelu; větší parcely a klikání z parcely na parcelu zblízka pohled nemění.
- Poloha mapy je v adrese (`#přiblížení/šířka/délka`), takže pohled jde obnovit nebo poslat dál.
- Přepínač **Mapa / Letecká** vlevo nahoře mění podklad: mapa OpenStreetMap, nebo letecké snímky
  ČÚZK (Ortofoto ČR). Na snímku jsou parcely kreslené světleji, aby byl vidět.
- **Filtr** vlevo nahoře: posuvník „Minimální výměra“ a zaškrtávátko pro každý druh pozemku. Mapa
  ihned skryje parcely, které nevyhovují, a filtr pod ovladači napíše, kolik parcel v celém okrese
  mu odpovídá a kolik hektarů mají dohromady. Nastavený filtr je taky v adrese stránky.
  Filtr se týká parcel: v přehledu okresu se na mapě projeví až po přiblížení.

Mapa potřebuje prohlížeč s WebGL 2. Parcely, jejich dlaždice i knihovna, která mapu kreslí, jsou
místní a fungují i bez připojení. Oba podklady se naopak stahují za běhu z internetu: mapa ze
serveru OpenStreetMap a letecké snímky přímo ze serveru ČÚZK. Letecký podklad tedy potřebuje
připojení a běžící službu ČÚZK; když nepůjde, parcely se nad prázdným podkladem zobrazí dál.

Vyzkoušeno v Chrome 159 (Windows) a ve Firefoxu 162 (Linux, softwarové vykreslování bez grafické
karty): mapa se vykreslí, kliknutí na parcelu otevře panel s údaji a aplikace nezapíše do konzole
žádnou chybu. Plynulost je měřená jen v Chrome.

## Zdroje dat, licence a cizí kód

| Co | Zdroj a licence | Jak je to v aplikaci |
|---|---|---|
| Parcely a hranice katastrálních území | **ČÚZK, 2026.** Otevřená data „Katastrální parcely – národní rozšíření“ (INSPIRE, soubory GML po katastrálních územích). Licence [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/legalcode.cs), [Podmínky poskytování prostorových dat ČÚZK](https://www.cuzk.gov.cz/Predpisy/Podminky-poskytovani-prostor-dat-a-sitovych-sluzeb/Podminky-poskytovani-prostorovych-dat-CUZK.aspx) | stahuje je příkaz `import`; v rohu mapy je „Parcely: ČÚZK, rok importu (CC BY 4.0, upraveno)“ s odkazem na podmínky i na licenci |
| Letecké snímky | **ČÚZK.** Ortofoto České republiky, stejná licence a stejné podmínky; veřejná prohlížecí služba `ags.cuzk.gov.cz/arcgis1/rest/services/ORTOFOTO_WM/MapServer` | stahují se za běhu, a jen když je podklad přepnutý na „Letecká“; v rohu mapy je „Letecké snímky: ČÚZK, rok (CC BY 4.0)“ |
| Podkladová mapa | © přispěvatelé OpenStreetMap, data pod licencí ODbL; dlaždice ze serveru `tile.openstreetmap.org` | stahuje se za běhu; v rohu mapy s odkazem na <https://www.openstreetmap.org/copyright> |
| [MapLibre GL JS](https://maplibre.org/) | 6.22.0, BSD-3-Clause | `public/vendor/maplibre-gl/` (knihovna, její worker, styl a text licence z balíčku `maplibre-gl` na npm). Jediná změna: ze dvou souborů `.mjs` je odstraněný poslední řádek s odkazem na zdrojovou mapu (`sourceMappingURL`), protože zdrojové mapy v repozitáři nejsou a prohlížeč by je marně hledal |

**Co s daty ČÚZK dělám.** Podmínky ČÚZK žádají u upraveného díla popis úpravy. Obsah dat neměním,
upravuji je pro zobrazení:

- ze souborů GML je převádím do databáze SQLite a z každé parcely beru jen parcelní číslo, výměru,
  obec a katastrální území, druh pozemku, způsob využití, údaj o budově, datum poslední změny,
  definiční bod a tvar;
- tvary řežu do vektorových dlaždic, souřadnice přitom zaokrouhluji na mřížku dlaždice a do
  přiblížení 15 tvary zjednodušuji;
- při oddálení (do přiblížení 13) malé parcely vynechávám;
- přehled okresu jsou součty a mediány, které z těch dat počítám sám.

Letecké snímky neupravuji, jen přes ně kreslím parcely.

Rok v uvedení zdroje se podle podmínek řídí aktuálností použitých dat. U parcel je to rok importu
(import bere soubory, které ČÚZK ten den nabízí), u leteckých snímků rok, kdy se na mapu díváte
(služba je živá).

Samotná data ČÚZK v repozitáři nejsou, stahují se až importem. Výjimky jsou malé: testovací soubor
`tests/fixtures/cpx-sample.xml` je výřez ze souboru k. ú. Jičín z roku 2026 (tři parcely, jedna
hranice a obrys území nahrazený čtvercem), seznam `resources/cadastral-units.csv` má kódy a názvy
katastrálních území ze stránky katastrálního pracoviště Jičín a snímky obrazovky v `docs/` ukazují
mapu s daty ČÚZK a OpenStreetMap.

## API

Odpovědi API jsou JSON v UTF-8. Souřadnice jsou vždy v pořadí `[zeměpisná délka, šířka]`,
ohraničující obdélníky `[minDélka, minŠířka, maxDélka, maxŠířka]`.

| Adresa | Co vrací |
|---|---|
| `GET /api/parcels/{id}` | detail parcely: parcelní číslo, výměra, katastrální území, obec, druh pozemku a způsob využití (kód i český název), jestli na ní stojí budova, datum poslední změny, definiční bod, ohraničující obdélník, geometrie jako GeoJSON a odkaz do Nahlížení do KN |
| `GET /api/parcels?unit=659541&number=1854` | nejvýš 10 parcel daného katastrálního území, jejichž číslo začíná zadaným textem |
| `GET /api/parcels/summary?minArea=5000&landTypes=ArableGround,Forest` | počet parcel a jejich výměra dohromady pro filtr mapy; oba parametry jsou nepovinné (bez `minArea` žádná nejmenší výměra, bez `landTypes` všechny druhy pozemků) |
| `GET /api/units` | naimportovaná katastrální území: kód, název, počet parcel, rozsah, bod, kam mapa píše název, a statistiky pro přehled okresu: výměra území, výměra a podíl orné půdy, počet parcel orné půdy, medián jejich výměry a výměra každého druhu pozemku |
| `GET /api/meta` | rozsah všech dat, počty území a parcel, verze dat, přiblížení, pro která existují dlaždice a od kterého jsou v nich všechny parcely, a legenda druhů pozemků s barvami |
| `GET /api/health` | jestli backend běží a jestli jsou naimportovaná data |

Chyby mají tvar `{"error": "…"}`: neznámá parcela vrací 404, špatně zadaný parametr 400.
Dokud nejsou naimportovaná žádná data, API odpovídá prázdnými seznamy a nulovými počty.

Vyzkoušet jde přímo v prohlížeči, například <http://localhost:8080/api/parcels/99632534010>.

Dlaždice mají adresu `GET /tiles/{přiblížení}/{x}/{y}.mvt?v=<verze dat>` a jsou binární (Mapbox
Vector Tile, posílané s kompresí gzip). Mají dvě vrstvy: `parcels` (identifikátor parcely, druh
pozemku, výměra) a `units` (hranice katastrálních území s kódem a názvem). Prázdná dlaždice je
odpověď 204, adresa mimo přiblížení 8 až 16 odpověď 404.

## Struktura projektu

```
.github/workflows/ testy na GitHubu: při každém pushi na PHP 8.2, 8.3 a 8.4
bin/console        vstupní bod pro příkazy z terminálu; tady se skládají objekty dohromady
docs/              snímky obrazovky pro tento soubor
public/            webový kořen: front controller (index.php) a stránka s mapou (index.html)
public/assets/     styl a JavaScript stránky: app.js, map.js, panel.js, legend.js, filter.js, api.js, format.js,
                   přehled okresu: overview.js (ukazatele a třídy barev) a unit-card.js (kartička u myši),
                   fade.js (plynulé rozsvícení a zhasnutí zvýraznění pod myší)
public/vendor/     MapLibre GL JS, knihovna, která mapu kreslí
resources/         seznam katastrálních území okresu a číselníky (druh pozemku, způsob využití)
src/Api/           JSON API (ParcelApi), číselníky s českými názvy (CodeList)
src/Cli/           příkazy pro bin/console (doctor, import, stats:build, tiles:build)
src/Domain/        Parcel, CadastralUnit, CadastralUnitOutline – neměnné datové objekty; LabelPoint – bod pro název území
src/Environment/   kontrola a oprava nastavení PHP
src/Http/          Request, Response, Router a registrace rout (App)
src/Import/        stažení souborů ČÚZK (HttpDownloader), čtení XML (CpxReader), import území (ParcelImporter)
src/Storage/       SQLite: připojení a schéma (Database), zápis a čtení parcel (ParcelRepository),
                   statistiky katastrálních území (UnitStatistics)
src/Tiles/         vektorové dlaždice: stavba (TileBuilder a jeho kroky), pravidla přiblížení (ZoomPolicy),
                   mezipaměť na disku (TileCache) a obě cesty, kudy se dlaždice posílá
src/Config.php     cesty k datům na jednom místě
src/autoload.php   načítání tříd (vlastní malý PSR-4 loader)
tests/             testy (PHPUnit)
composer.json      jen kvůli PHPUnitu; aplikace žádný balíček nepotřebuje
var/               generovaná data: stažené soubory, databáze, dlaždice (není ve verzování)
```

## Testy

```
composer install
php vendor/bin/phpunit
```

Kdo nemá Composer nainstalovaný, může si podle <https://getcomposer.org/download/> stáhnout soubor
`composer.phar` do složky projektu a první řádek pustit jako `php composer.phar install`.

Testů je 263. Nechodí na síť: stahování v nich zastupuje třída, která se vůči importu chová jako
server ČÚZK. Na GitHubu se pouštějí při každém pushi na PHP 8.2, 8.3 a 8.4.

PHPUnit potřebuje rozšíření `mbstring`, které samotná aplikace nepoužívá. `doctor` proto jeho
chybění hlásí jen jako varování, ne jako chybu, a `doctor --fix-ini` ho ve Windows zapne spolu
s ostatními.

## Zápisník

Tady je to podstatné ve zkratce. Úplný zápisník se všemi 36 rozhodnutími, vším, co mě po cestě
překvapilo, a dalšími náměty na pokračování je v [docs/zapisnik.md](docs/zapisnik.md), všechna
měření v [docs/mereni.md](docs/mereni.md).

### Hlavní rozhodnutí

- **Data stahuji předem, ne živě z WFS.** WFS vrátí na jeden dotaz nejvýš 30 000 parcel a 10 000 ha,
  okres má přes 88 000 ha, a předvedení nemá záviset na cizí službě. Import je opakovatelný příkaz.
- **Datová sada CPX po katastrálních územích, souřadnice ETRS89.** Na rozdíl od základní sady
  INSPIRE obsahuje druh pozemku a způsob využití a odpadá převod ze S-JTSK.
- **Čisté PHP bez frameworku a bez běhových závislostí, data v SQLite.** Ke spuštění stačí samotné PHP.
- **XML čtu proudově přímo ze ZIPu.** Soubor Jičína má po rozbalení 239 MB. `XMLReader` přeskakuje
  všechno, co není parcela, a import si vystačí s několika MiB paměti.
- **Import nahradí celé katastrální území v jedné transakci.** Dá se opakovat a při chybě zůstanou
  v databázi původní data.
- **Mapa dostává vektorové dlaždice, které staví PHP.** Prohlížeč stahuje jen to, co je vidět,
  a kreslí grafická karta. Hotové dlaždice leží na disku ve složce podle verze dat a server je
  posílá dřív, než sestaví zbytek aplikace.
- **Co je v dlaždici, řídí jedno pravidlo.** Od přiblížení 14 všechny parcely. Při větším oddálení
  jen ty, které zaberou aspoň 4 pixely obrazovky, a jejich tvary zjednodušené o osminu pixelu.
- **Při oddálení mapa ukazuje přehled okresu.** Parcela je tam menší než pixel, proto mapa vybarví
  celá katastrální území podle statistik spočítaných při importu. Při přiblížení se přehled plynule
  prolne do parcel.
- **Rozhoduje měření, ne plán.** Režim WAL v SQLite a autoloader Composeru stály každý požadavek
  dohromady přes 15 ms. Po změření jsem obojí vyměnil.

### Co mě překvapilo

- Soubor jednoho katastrálního území má 7,5 MB v ZIPu a 239 MB po rozbalení; parcely jsou v něm menšina.
- Souřadnice v souborech ETRS89 jsou v pořadí šířka, délka, tedy opačně, než čekají mapové knihovny.
- Katastrální území není obec: Robousy jsou samostatné území, ale jejich parcely patří pod obec Jičín.
- Dotaz do prostorového indexu R\*Tree nejdřív nevracel nic a nehlásil chybu. PDO posílá čísla jako
  text; pomohlo přetypování přímo v SQL.
- MapLibre od verze 6 existuje už jen jako moduly JavaScriptu (`.mjs`).
- Celý okres se kreslí snáz než samotné město, protože pole a lesy jsou velké: na přiblížení 10 se
  vykreslí 62 % plochy okresu, u čtyř území kolem Jičína jen 45 %.
- Vestavěný server PHP spuštěný jako `localhost:8080` poslouchal ve Windows jen na IPv6.

### Výkon ve zkratce

Měřeno 13. 12. 2026 na vývojovém počítači (Windows 11, PHP 8.4.28, grafická karta RTX 3080), celý okres.

| Co | Hodnota |
|---|---|
| Rozsah | 240 katastrálních území, 271 688 parcel |
| Stažení a import okresu | 151 MB, asi 4 minuty; databáze 161 MiB |
| Sestavení všech dlaždic | 12 498 dlaždic, 56 MiB po kompresi, asi 4,5 minuty |
| První načtení mapy s celým okresem | 9 dlaždic, 697 KiB, připraveno za 0,4 s |
| Hotová dlaždice | medián 3,4 ms |
| Detail parcely | medián 5,7 ms |
| Plynulost v Chrome | medián snímku 6,1 ms (165 snímků za sekundu), žádná úloha nad 50 ms |

### Co bych s více časem udělal jinak

- **Vlastníci.** Otevřená data neobsahují vlastníka ani list vlastnictví, a to je pro výkup
  pozemků podstatné. Vedlo by to přes placené služby ČÚZK (dálkový přístup). Platí se tam za
  každý výstup, takže bych vlastníka načítal až k parcele, o kterou je zájem.
- **Automatické aktualizace.** Katastr se průběžně mění: parcely se dělí, slučují a vznikají
  nové. Ze 240 souborů stažených 13. 12. jich 88 mělo na serveru datum změny z předchozího
  týdne. ČÚZK soubory obnovuje jednou denně a import už pozná, které se změnily, jen ho zatím
  spouštím ručně. Chybí spouštět ho každou noc automaticky a po změně jednoho území přestavět
  jen jeho dlaždice; teď se zahodí všechny. Mapa by pak nebyla starší než zhruba den.
- **Nasazení na server s přihlášením.** Teď aplikace běží jen na mém počítači na vývojovém
  serveru PHP, který vyřizuje jeden požadavek po druhém. Na běžném webovém serveru by ji přes
  adresu otevřel každý, komu dáme přístup, a zvládla by víc lidí najednou. Přibylo by
  přihlášení; s údaji o vlastnících by bylo nutné.
- **Slučování sousedních parcel stejného druhu při oddálení.** Teď malé parcely při oddálení
  vynechávám, takže na přiblížení 10 je vykresleno 62 % plochy okresu a v zástavbě zůstávají
  mezery. Sousední parcely stejného druhu (třeba sad vedle sadu) by se při oddálení spojily do
  jedné plochy a při přiblížení zase rozpadly na jednotlivé parcely. Obraz by byl souvislý
  a dlaždice menší. Chce to spolehlivé sjednocování mnohoúhelníků, které jsem v čistém PHP psát
  nechtěl; databáze PostGIS na to má hotovou funkci.

### Jak jsem používal AI

Při práci na úloze jsem používal Claude.

- **Plánování a rešerše** jsem dělal s Claudem v chatu: ověření zdrojů ČÚZK, srovnání možných
  postupů a sepsané zadání krok za krokem. Ve stejném chatu jsem nechával zkontrolovat každý
  hotový krok; tam vzniklo i závěrečné zkrácení tohoto souboru a kontrola ve Firefoxu.
- **Kód** psal Claude Code ve VS Code, krok za krokem podle toho zadání. Commity proto mají
  v patičce řádek `Co-Authored-By`. Stejně vznikal i tento soubor a měření v něm: Claude Code je
  psal a pouštěl jako součást každého kroku.
- **Já** jsem u každého kroku rozhodoval (postup, prahové hodnoty, která rozšíření ano a která
  ne), aplikaci jsem spouštěl a kontroloval a četl jsem zprávu a commity každého kroku.

### Kolik času to zabralo

Na úloze jsem strávil zhruba 5 hodin.
