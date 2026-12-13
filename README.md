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
[rozhodnutí](#rozhodnutí), [co mě překvapilo](#co-mě-překvapilo),
[co bych s více časem udělal jinak](#co-bych-s-více-časem-udělal-jinak),
[jak jsem používal AI](#jak-jsem-používal-ai), [kolik času to zabralo](#kolik-času-to-zabralo)
a měření.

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

Za proxy stačí nastavit proměnnou prostředí `HTTPS_PROXY` ve tvaru `http://server:port`. Tuhle cestu
jsem ale neměl kde vyzkoušet.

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
pak první zobrazení každého místa pomalejší (čísla jsou v zápisníku).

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
  a „Typická velikost parcely orné půdy“ (co přesně znamenají, je v zápisníku). Území pod myší si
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

Vyzkoušeno je to zatím jen v Chrome 159. Firefox na tomhle počítači není, zbývá ho ověřit.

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

### Rozhodnutí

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
s 8 a 2 pixely (tabulky jsou v části „Co jsem naměřil: celý okres“). **Zůstávají čtyři.** Se dvěma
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
popis úprav je v části „Zdroje dat, licence a cizí kód“. Původně tam bylo jen „© ČÚZK“.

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
s územími by první načtení zmenšila; nechal jsem to být a je to první položka v části „Co bych
s více časem udělal jinak“.

### Co mě překvapilo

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

### Co bych s více časem udělal jinak

- **Dlaždice jen s územími pro první pohled.** Pohled na celý okres stáhne 697 KiB dlaždic
  i s parcelami, které přehled okresu zakrývá. Malá samostatná sada dlaždic jen s hranicemi území
  by první načtení zmenšila.
- **Skutečný webový server místo vývojového.** Vestavěný server PHP vyřizuje jeden požadavek po
  druhém, statické soubory nekomprimuje (samotná MapLibre má 1,7 MB) a bez opcache překládá
  každý soubor PHP při každém požadavku znovu. Pro provoz bych použil běžný webový server
  s opcache a kompresí; hotové dlaždice by pak mohl posílat rovnou on, bez PHP.
- **Slučování sousedních parcel stejného druhu při oddálení.** Teď malé parcely při oddálení
  vynechávám, takže na přiblížení 10 je vykresleno 62 % plochy okresu a v zástavbě zůstávají
  mezery. Sloučené plochy by daly souvislý obraz a menší dlaždice. Chce to ale spolehlivé
  sjednocování mnohoúhelníků, které jsem v čistém PHP psát nechtěl.
- **PostGIS pro větší území.** Okresu SQLite stačí. Pro kraj nebo celou republiku bych přešel na
  PostGIS, která umí dlaždice stavět sama a tvary slučovat a zjednodušovat.
- **Přírůstkové aktualizace.** Import, který změní jediné území, zahodí všechny dlaždice. Šlo by
  přestavět jen ty nad změněným územím.
- **Testy JavaScriptu.** PHP má 263 testů, JavaScript žádný; mapu jsem zkoušel skriptem
  v prohlížeči a ručně. Aspoň funkce bez mapy (třídy přehledu, formátování, filtr) by si testy
  zasloužily.
- **Vlastníci.** Otevřená data neobsahují vlastníka ani list vlastnictví, a to je pro výkup
  pozemků podstatné. Vedlo by to přes placené služby ČÚZK.

### Jak jsem používal AI

Úlohu jsem dělal s pomocí AI a říkám to otevřeně.

- **Plánování a rešerše** jsem dělal s Claudem v chatu: ověření zdrojů ČÚZK, srovnání možných
  postupů a sepsané zadání krok za krokem. Ve stejném chatu jsem nechával zkontrolovat každý
  hotový krok.
- **Kód** psal Claude Code ve VS Code, krok za krokem podle toho zadání. Commity proto mají
  v patičce řádek `Co-Authored-By`. Stejně vznikal i tento soubor a měření v něm: Claude Code je
  psal a pouštěl jako součást každého kroku.
- **Já** jsem u každého kroku rozhodoval (postup, prahové hodnoty, která rozšíření ano a která
  ne), aplikaci jsem spouštěl a kontroloval a četl jsem zprávu a commity každého kroku.

### Kolik času to zabralo

> **DOPLNIT PŘED ODESLÁNÍM:** celkem ___ hodin. (Zadání počítá se 4 až 12 hodinami; pokud to
> bylo víc, patří sem i věta proč.)

### Co jsem naměřil: import

Měřeno 13. 12. 2026 na vývojovém počítači (Windows 11, PHP 8.4.28), výchozí čtyři katastrální území.
Časy jsou po přechodu z režimu WAL na rollback žurnál; s WAL trval import ze souborů na disku 5,0 s.

| Co | Hodnota |
|---|---|
| Parcel celkem | 17 577 (Jičín 12 307, Robousy 2 451, Holín 1 798, Valdice 1 021) |
| Stažená data (4 soubory ZIP) | 10,2 MB |
| První import z prázdné složky `var/`, včetně stahování | 7,4 s |
| Z toho Jičín (stažení i import) | 4,4 s |
| Import Jičína ze souboru, který už je na disku | 3,4 s |
| Import všech čtyř území ze souborů na disku | 5,8 s |
| Druhé spuštění, nic se nezměnilo | 0,9 s |
| Nejvyšší spotřeba paměti | 4,0 MiB (limit PHP je 128 MiB) |
| Velikost databáze | 10,5 MiB |

Počet parcel Jičína v databázi (12 307) jsem ověřil proti staženému souboru: nezávisle na parseru
jsem v něm spočítal značky `CadastralParcel` a vyšlo stejné číslo. Že výchozí čtyři území opravdu
sousedí, jsem ověřil na jejich hranicích: Holín, Valdice i Robousy mají s Jičínem společné
hraniční body.

### Co jsem naměřil: API

Měřeno 13. 12. 2026 na stejném počítači programem `curl` proti vestavěnému serveru PHP, nad
výchozími čtyřmi katastrálními územími. Čas je celý požadavek včetně navázání spojení.

| Co | Medián | 95 % požadavků do | Nejdéle |
|---|---|---|---|
| Detail parcely, 200 náhodných parcel | 2,7 ms | 17,9 ms | 30,5 ms |
| Hledání podle čísla, 10 různých dotazů | 5,6 ms | 14,4 ms | 24,3 ms |
| `/api/meta`, 10× | 3,3 ms | 3,7 ms | 14,4 ms |
| `/api/units` včetně bodů pro názvy území, 30× | 4,3 ms | 4,7 ms | 5,0 ms |
| `/api/health` (bez databáze), 10× | 1,7 ms | 3,3 ms | 11,0 ms |

Medián detailu parcely se vyvíjel takhle: 20,5 ms s režimem WAL, 6,7 ms po přechodu na rollback
žurnál, 2,7 ms po vyřazení autoloaderu Composeru. Vysoké hodnoty ve sloupcích vpravo jsou náhodné
prodlevy serveru popsané výše.

### Co jsem naměřil: dlaždice

Všechno 13. 12. 2026 na stejném počítači, výchozí čtyři katastrální území (17 577 parcel).

**Stavba všech dlaždic** příkazem `php bin/console tiles:build` z prázdné mezipaměti:

| Přiblížení | Dlaždic | Z toho prázdných | Před kompresí | Po kompresi | Největší dlaždice | Čas |
|---|---|---|---|---|---|---|
| 8 | 1 | 0 | 0,8 KiB | 0,6 KiB | 0,8 KiB | 0,0 s |
| 9 | 1 | 0 | 3,1 KiB | 2,3 KiB | 3,1 KiB | 0,0 s |
| 10 | 1 | 0 | 26,7 KiB | 18,0 KiB | 26,7 KiB | 0,1 s |
| 11 | 1 | 0 | 100,2 KiB | 67,2 KiB | 100,2 KiB | 0,1 s |
| 12 | 4 | 0 | 264,7 KiB | 180,8 KiB | 159,9 KiB | 0,3 s |
| 13 | 12 | 2 | 535,5 KiB | 367,0 KiB | 259,8 KiB | 0,7 s |
| 14 | 35 | 12 | 852,0 KiB | 576,9 KiB | 192,1 KiB | 1,1 s |
| 15 | 108 | 41 | 980,2 KiB | 691,7 KiB | 77,6 KiB | 2,2 s |
| 16 | 374 | 156 | 1 274,9 KiB | 955,0 KiB | 27,9 KiB | 5,8 s |
| **celkem** | **537** | **211** | **4 038,2 KiB** | **2 859,5 KiB** | **259,8 KiB** | **10,4 s** |

Nejvyšší spotřeba paměti 4,0 MiB. Největší je dlaždice 13/4445/2762 se středem Jičína.

**Jak jsem vybral hranici 4 pixelů.** Největší dlaždice a podíl plochy území, který se při daném
přiblížení vykreslí, pro různé nejmenší velikosti parcely:

| Nejmenší parcela | Přiblížení 10 | Přiblížení 11 | Přiblížení 12 | Přiblížení 13 |
|---|---|---|---|---|
| 1 pixel | 90,7 KiB, 76 % plochy | 224,8 KiB, 91 % | 334,1 KiB, 99 % | 320,7 KiB, 100 % |
| 2 pixely | 56,2 KiB, 64 % | 149,3 KiB, 84 % | 246,7 KiB, 96 % | 299,8 KiB, 99 % |
| **4 pixely** | **26,7 KiB, 45 %** | **100,2 KiB, 76 %** | **159,9 KiB, 91 %** | **259,8 KiB, 99 %** |
| 8 pixelů | 10,1 KiB, 24 % | 62,6 KiB, 64 % | 101,0 KiB, 84 % | 190,7 KiB, 96 % |

Čtyři území se na obrazovku vejdou kolem přiblížení 13, kde se při 4 pixelech kreslí 99 % plochy.
Přiblížení 10 a 11 budou důležitá až pro celý okres, kde bude v jedné dlaždici mnohonásobně víc
parcel; proto tam nechávám rezervu a konečné číslo určím až z měření celého okresu.

**Posílání dlaždic** vestavěným serverem PHP:

| Co | Výsledek |
|---|---|
| Hotová dlaždice (přiblížení 14, 126 KiB po kompresi), 200× | medián 1,2 ms; 95 % do 13,3 ms; nejdéle 24,0 ms |
| Táž hotová dlaždice běžnou cestou přes celou aplikaci, 200× | medián 3,3 ms; 95 % do 14,6 ms; nejdéle 24,3 ms |
| Dlaždice přiblížení 16 ve středu města, která ještě není postavená, 20 různých | 22 až 65 ms práce PHP, první požadavek po startu serveru 136 ms |
| Stavba takové dlaždice bez serveru, v příkazu `tiles:build` | 11 ms |
| Nejtěžší dlaždice (13/4445/2762), samotná stavba | 233 ms |
| Obrazovka 20 hotových dlaždic, 6 spojení najednou jako prohlížeč, 30 opakování | medián 25 až 30 ms podle přiblížení; nejhůř 53 ms |
| Obrazovka 20 hotových dlaždic, jedna po druhé, 30 opakování | medián 73 až 118 ms; nejlépe 24 ms; nejhůř 285 ms |
| Obrazovka 20 dlaždic, z nichž žádná není postavená | 0,9 až 1,4 s |
| Celé naimportované území na přiblížení 13: 12 dlaždic, 367 KiB | medián 24 ms |

Obrazovku jsem měřil jako blok 5 × 4 dlaždic kolem středu Jičína na přiblíženích 12 až 16. Rozdíl
mezi „nejlépe 24 ms“ a mediánem u řady po jedné jsou zmíněné náhodné prodlevy serveru; samotných
20 dlaždic po 1,2 ms dává právě těch 24 ms. Poslední dva řádky ukazují, proč se dlaždice staví
předem.

### Co jsem naměřil: mapa v prohlížeči

Měřeno 13. 12. 2026 skriptem, který ovládá Chrome 159 bez okna (headless) přes jeho ladicí
rozhraní, okno 1366 × 768, výchozí čtyři katastrální území, dlaždice postavené předem.
Počítač má výkonnou grafickou kartu (NVIDIA GeForce RTX 3080) a prohlížeč kreslil 165 snímků
za sekundu; na slabším stroji budou časy snímků jiné.

**Co se stahuje.** Mezipaměť prohlížeče byla před měřením prázdná.

| Pohled | Dlaždic parcel | Přeneseno | Jedna dlaždice (medián / nejdéle) | Vše naše staženo za |
|---|---|---|---|---|
| První načtení stránky, celé území | 4 | 182 KiB | 6,5 / 6,9 ms | 122 ms od začátku načítání |
| Přiblížení 10 | 1 | 18 KiB | 2,9 ms | 16 ms |
| Přiblížení 13 | 8 (1 prázdná) | 357 KiB | 9,8 / 11,9 ms | 25 ms |
| Přiblížení 14, střed Jičína | 12 (1 prázdná) | 517 KiB | 13,3 / 19,0 ms | 41 ms |
| Přiblížení 16, střed Jičína | 8 | 136 KiB | 7,8 / 10,1 ms | 19 ms |
| Přiblížení 19 (dlaždice z přiblížení 16) | 4 | 29 KiB | 3,6 / 4,1 ms | 11 ms |

„Vše naše“ jsou dlaždice parcel a odpovědi API, bez podkladové mapy OpenStreetMap. Při návratu
na místo, kde už mapa byla, se nepřenáší nic: dlaždice si prohlížeč drží.

**Plynulost.** Délku každého snímku jsem zaznamenával přímo ve stránce (`requestAnimationFrame`)
při pohybu myší, který posílal skript.

| Co se s mapou dělo | Snímků | Medián | 99 % snímků do | Nejdelší snímek |
|---|---|---|---|---|
| Tažení mapy tam a zpět, celé území | 1 046 | 6,1 ms | 6,3 ms | 6,6 ms |
| Kolečkem z celého území až na přiblížení 20 | 828 | 6,1 ms | 6,3 ms | 10,6 ms |
| Kolečkem zpět na celé území | 795 | 6,1 ms | 6,4 ms | 6,5 ms |
| Tažení ve středu Jičína na přiblížení 14,5 (všechny parcely s hranicemi) | 1 044 | 6,1 ms | 6,3 ms | 7,0 ms |
| Pohyb myši přes parcely na přiblížení 16,5 (zvýrazňování) | 563 | 6,1 ms | 6,3 ms | 6,4 ms |

Při druhém průchodu s dlaždicemi v mezipaměti prohlížeče vyšla čísla stejně, jediný delší snímek
měl 30,3 ms. Žádný snímek nepřesáhl 33 ms a prohlížeč nenahlásil žádnou dlouhou úlohu (nad 50 ms).

Stránka bez knihovny má 23 kB, MapLibre 1,7 MB; vestavěný server PHP statické soubory nekomprimuje.

### Co jsem naměřil: celý okres

Měřeno 13. 12. 2026 na stejném počítači. Při měření na něm běžely i jiné programy; samotné
vyřízení požadavku (statický soubor) trvalo 1,6 ms proti 0,4 ms při dřívějších měřeních, takže
časy odpovědí v téhle části nejde přímo srovnávat s tabulkami výše.

**Import** příkazem `php bin/console import --all`:

| Co | Hodnota |
|---|---|
| Katastrálních území | 240 ve 111 obcích, žádné neselhalo |
| Parcel | 271 688 (v jednom území 161 až 12 307, medián 847) |
| Výměra všech parcel | 88 686 ha |
| Stažená data | 240 souborů ZIP, 151,0 MB |
| Stažení a import 236 území (čtyři výchozí už byla aktuální) | 244,7 s |
| Druhé spuštění, nic se nezměnilo | 66,3 s, z toho 48 s jsou pauzy mezi dotazy na server ČÚZK (240 × 0,2 s) |
| Nejvyšší spotřeba paměti | 2,0 MiB |
| Velikost databáze | 161,4 MiB, z toho geometrie parcel 87,0 MiB |

Přísné čtení souborů vydrželo: žádné území nemělo neočekávanou strukturu a žádné číslo parcely
se v okrese neopakovalo.

**Dlaždice** příkazem `php bin/console tiles:build`, pravidlo 4 pixely:

| Přiblížení | Dlaždic | Z toho prázdných | Před kompresí | Po kompresi | Největší dlaždice | Čas |
|---|---|---|---|---|---|---|
| 8 | 2 | 0 | 70,7 KiB | 47,7 KiB | 41,3 KiB | 1,2 s |
| 9 | 4 | 0 | 202,1 KiB | 138,9 KiB | 120,5 KiB | 0,9 s |
| 10 | 9 | 3 | 1 042,5 KiB | 694,5 KiB | 602,9 KiB | 1,9 s |
| 11 | 20 | 5 | 3 335,7 KiB | 2 241,9 KiB | 571,3 KiB | 4,0 s |
| 12 | 54 | 13 | 6 929,3 KiB | 4 780,6 KiB | 389,9 KiB | 7,2 s |
| 13 | 176 | 49 | 11 003,4 KiB | 7 737,5 KiB | 290,0 KiB | 11,1 s |
| 14 | 630 | 192 | 15 205,5 KiB | 10 802,7 KiB | 232,2 KiB | 19,7 s |
| 15 | 2 360 | 742 | 17 801,1 KiB | 13 071,2 KiB | 77,7 KiB | 50,7 s |
| 16 | 9 243 | 3 076 | 23 323,7 KiB | 17 997,6 KiB | 33,0 KiB | 164,5 s |
| **celkem** | **12 498** | **4 080** | **77,1 MiB** | **56,2 MiB** | **602,9 KiB** | **261,1 s** |

Nejvyšší spotřeba paměti 8,0 MiB. Čtyři dlaždice přesahují 500 KiB, které jsem si dal jako strop:
10/555/345 (602,9 KiB, po kompresi 400,0 KiB) a tři na přiblížení 11 (571,3, 560,6 a 505,9 KiB).

**Nejmenší kreslená parcela: 8, 4 nebo 2 pixely.** Pro každé přiblížení podíl plochy okresu,
který se vykreslí, největší dlaždice a počet dlaždic nad 500 KiB:

| Přiblížení | 8 pixelů | 4 pixely (teď) | 2 pixely |
|---|---|---|---|
| 8 | 9 %, 33 KiB | 14 %, 41 KiB | 20 %, 58 KiB |
| 9 | 20 %, 69 KiB | 30 %, 121 KiB | 45 %, 262 KiB |
| 10 | 45 %, 289 KiB | 62 %, 603 KiB, 1 nad | 78 %, 1 089 KiB, 2 nad |
| 11 | 78 %, 369 KiB | 88 %, 571 KiB, 3 nad | 93 %, 804 KiB, 6 nad |
| 12 | 93 %, 282 KiB | 97 %, 390 KiB | 99 %, 508 KiB, 1 nad |
| 13 | 99 %, 217 KiB | 100 %, 290 KiB | 100 %, 334 KiB |
| Všechny dlaždice přiblížení 8–13 | 17,4 MiB | 22,1 MiB | 26,8 MiB |

Okres jsou hlavně velká pole a lesy, proto se tu při stejném pravidle vykreslí větší část plochy
než u čtyř území kolem města (na přiblížení 10 při 4 pixelech 62 % proti 45 %).

**Silnější zjednodušení tvarů** (pravidlo 4 pixely), největší dlaždice:

| Tolerance | Přiblížení 10 | Přiblížení 11 | Přiblížení 12 |
|---|---|---|---|
| 1 jednotka (teď) | 602,9 KiB | 571,3 KiB | 389,9 KiB |
| 2 jednotky | 543,0 KiB | 512,7 KiB | 355,3 KiB |
| 3 jednotky | 515,8 KiB | 486,7 KiB | 342,4 KiB |
| 4 jednotky | 497,4 KiB | 471,2 KiB | 333,1 KiB |

**Mapa v prohlížeči** (Chrome 159 bez okna, okno 1366 × 768, prázdná mezipaměť prohlížeče, každé
měření dvakrát). Celý okres se do okna vejde na přiblížení 10,06, kreslí se tedy z dlaždic
přiblížení 10. „Připraveno“ je okamžik, kdy worker předal stránce poslední zpracovanou dlaždici.

| Pohled | Dlaždic | Přeneseno, 4 px / 2 px | Připraveno, 4 px / 2 px |
|---|---|---|---|
| První načtení stránky, celý okres | 9 (3 prázdné) | 697 / 1 210 KiB | 373 / 428–434 ms od začátku načítání |
| Přiblížení 11, okolí Jičína | 9 | 2 049 / 2 800 KiB | 292–323 / 388–397 ms |
| Přiblížení 12, okolí Jičína | 12 | 2 581 / 3 107 KiB | 334–337 / 403–404 ms |
| Přiblížení 13, okolí Jičína | 6 | 659 / 726 KiB | 98–99 / 117–121 ms |
| Přiblížení 14, střed Jičína | 12 | 636 KiB | 176–190 ms |
| Přiblížení 16, střed Jičína | 8 | 136 KiB | 47–58 ms |

Jedna dlaždice přišla podle pohledu za 9 až 32 ms (medián), nejdéle za 49 ms. Prohlížeč při
načítání nenahlásil žádnou dlouhou úlohu (nad 50 ms). Mapa se přestane překreslovat asi 0,6 s po
skoku na nové místo; to je postupné objevování dlaždic, které MapLibre dělá sama.

Plynulost jsem měřil stejně jako dřív (délka snímků při tažení mapy, při kolečku z celého okresu
na přiblížení 20 a zpět, při tažení na přiblíženích 11,5 až 14,5 a při pohybu myši nad parcelami).
Medián snímku byl ve všech případech 6,1 ms u obou variant. Ve třech z deseti průchodů (dvakrát
se 4 pixely, jednou se 2 pixely) klesl prohlížeč na několik sekund na 70 až 150 snímků za sekundu
se snímky většinou do 21 ms; na variantě to nezáviselo. Nejdelší jednotlivé snímky měly 78,7 ms, 66,8 ms
a 42,5 ms, každý jednou. Dlouhou úlohu prohlížeč nenahlásil žádnou.

**API nad celým okresem** (curl, vestavěný server PHP):

| Co | Medián | 95 % požadavků do |
|---|---|---|
| Statický soubor (pro srovnání) | 1,6 ms | 2,0 ms |
| `/api/health`, 30× | 3,4 ms | 3,7 ms |
| Detail parcely, 200 náhodných parcel | 5,7 ms | 6,9 ms |
| Hledání podle čísla, 10 dotazů | 11,5 ms | 20,9 ms |
| `/api/meta`, 30× | 19,5 ms | 20,5 ms |
| `/api/units`, 30× | 98,8 ms | 103,3 ms |
| Hotová dlaždice přiblížení 16, 200× | 3,4 ms | 3,8 ms |
| Největší hotová dlaždice (400 KiB po kompresi), 100× | 3,8 ms | 25,0 ms |

`/api/units` a `/api/meta` s velikostí okresu zpomalily víc, než jsem čekal; proč, je
v „Co mě překvapilo“.

### Co jsem naměřil: rozšíření

Měřeno 13. 12. 2026 nad celým okresem. Samotné vyřízení požadavku (statický soubor) trvalo při
těchto měřeních 0,9 ms.

**Filtr.**

| Co | Hodnota |
|---|---|
| Dotaz pro součet bez indexu (čte řádky parcel) | 90 až 163 ms |
| Tentýž dotaz z indexu (druh pozemku, výměra) | 10 až 21 ms |
| Index s opačným pořadím sloupců (výměra, druh pozemku) | 0,3 ms pro 10 ha, ale 77 ms bez omezení |
| Velikost indexu, velikost databáze s ním | 6,1 MiB, 167,5 MiB |
| Vytvoření indexu v hotové databázi (jednou, při prvním otevření) | 0,4 s |
| `/api/parcels/summary` přes server, šest různých filtrů po 50 dotazech | medián 15 až 25 ms |
| Od pohybu posuvníku po překreslený obraz: celý okres | 51 až 100 ms |
| Totéž na přiblížení 12 / 14 / 16 | 79 až 300 ms / 25 až 164 ms / 11 až 47 ms |
| Přejetí všech devíti zastávek, jedna na snímek | 1 dotaz na součet, žádná dlaždice znovu |

Medián snímku při změnách filtru zůstal 6,1 ms a prohlížeč nenahlásil žádnou dlouhou úlohu.
Jednou jsem naměřil jediný snímek dlouhý 164 ms (přiblížení 16, první změna); zopakovat se mi
ho nepodařilo.

**Letecký snímek.** Okno 1366 × 768, měřeno v prohlížeči.

| Co | Hodnota |
|---|---|
| Dotazy na server ČÚZK, dokud je vybraná mapa | 0 |
| Dlaždice snímku po přepnutí na přiblížení 16,5 | 40 |
| Dlaždice snímku pro jeden pohled na přiblížení 12 / 14 / 18 / 20 | 28 (795 KiB) / 28 (775 KiB) / 24 (551 KiB) / 12 (194 KiB) |
| Dlaždice snímku pro pohled na celý okres | 24 (1 007 KiB) |
| Odpověď serveru ČÚZK na jednu dlaždici (šest zkušebních dotazů) | 0,09 až 0,14 s |

Žádný dotaz na dlaždici snímku neselhal a konzole prohlížeče zůstala prázdná.

**Přehled okresu.** Okno 1366 × 768, hotové dlaždice.

| Co | Hodnota |
|---|---|
| Výpočet statistik všech 240 území (`stats:build`) | 0,5 s; s první verzí dotazu 66 s |
| Velikost obou tabulek se statistikami | 64 KiB |
| `/api/units` před změnou, 50× | medián 51,7 ms, 95 % do 61,9 ms |
| `/api/units` po změně, 50× | medián 6,9 ms, 95 % do 11,3 ms |
| Velikost odpovědi `/api/units` před / po | 35 kB / 104 kB |
| První načtení se zapnutým přehledem: dlaždice | 9 dlaždic přiblížení 10 (3 prázdné), 697 KiB, stejně jako bez přehledu |
| První načtení: dlaždice zpracované a předané stránce (dvě měření) | 368 a 389 ms od začátku načítání |
| Medián snímku při tažení okresu, kolečkem dovnitř a ven a při tažení na přiblížení 11,5 / 12,5 / 13,5 | 7,6 ms se zapnutým přehledem, 7,5 až 7,7 ms s vypnutým |
| Myš přes území s kartičkou, kolečkem přes prolnutí tam a zpět, změna ukazatele, kliknutí a přílet k území (tři průchody) | medián 7,6 až 7,8 ms, nejdelší snímek 14,7 ms, žádná dlouhá úloha |
| Tažení uprostřed prolnutí, osm průchodů střídavě se zapnutým a vypnutým přehledem | medián vždy 7,6 ms; nejdelší snímek zapnutý 46 ms, vypnutý 140 ms |

`/api/units` jsem před změnou měřil znovu, ve stejné chvíli jako po ní; v den měření celého
okresu trvalo 98,8 ms. Odpověď je větší, protože nově nese výměru každého druhu pozemku pro
každé území.

Při tomhle měření prohlížeč kreslil 131 snímků za sekundu (medián 7,6 ms), při měření celého
okresu 165 (6,1 ms). Proč, jsem nezjišťoval; zapnutý a vypnutý přehled proto srovnávám jen
uvnitř jednoho měření. Ojedinělé delší snímky (do 220 ms, nejvýš čtyři na průchod) se objevily
hlavně při tažení na přiblížení 11 až 11,5, a to se zapnutým i s vypnutým přehledem, takže je
přehledu nepřičítám. Konzole prohlížeče zůstala při všech měřeních prázdná.

**Přílet ke kliknuté parcele.** Okno 1366 × 768. Mapa přiletí jen tehdy, když by se parcela
na obrazovce zvětšila aspoň 2,25krát, tedy když i s okrajem zabírá méně než asi pětinu volné
mapy. Let nemá pevnou délku: stejně jako přílet ke katastrálnímu území v přehledu letí rychlostí,
kterou MapLibre odvozuje ze vzdálenosti (jedna společná konstanta `FLIGHT_SPEED`), takže krátký
skok je hotový dřív a dlouhý let trvá déle.

| Co jsem zkusil | Co mapa udělala |
|---|---|
| Parcela 254 m² kliknutá z přiblížení 14 | přílet na přiblížení 18, parcela vlevo od panelu |
| Pole 4 ha z přiblížení 14 | přílet na přiblížení 16,33, pole vyplní výšku mapy |
| Největší parcela orné půdy v okrese (50,8 ha) z přiblížení 14 | pohled se nezměnil |
| Největší parcela v okrese (les, 201 ha) z přiblížení 14 | pohled se nezměnil |
| Tři sousední parcely po sobě na přiblížení 17 | pohled se nezměnil ani jednou |
| Dvě sousední parcely po sobě na přiblížení 16 | první přílet na přiblížení 18, druhá už bez pohybu |

Medián snímku byl ve všech případech 6,1 ms, nejdelší snímek 30 ms, žádná dlouhá úloha
a prázdná konzole.

Jak dlouho oba lety trvají, od kliknutí do konce pohybu:

| Let | Doba | Nejdelší snímek |
|---|---|---|
| Přehled: území uprostřed okresu (Jičín), z přiblížení 10,06 na 12,77 | 1,16 s | 24,3 ms |
| Přehled: území v rohu okresu, z přiblížení 10,06 na 13,88 | 1,80 s | 17,8 ms |
| Parcela z přiblížení 16 na 18 | 0,90 s | 18,2 ms |
| Pole z přiblížení 14 na 17,21 | 1,38 s | 24,3 ms |
| Parcela 254 m² z přiblížení 14 na 18 | 1,72 s | 30,4 ms |
| Parcela z přiblížení 12,5 na 18 | 2,36 s | 24,2 ms |

Medián snímku 6,1 ms, žádná dlouhá úloha. Původně měl přílet k parcele pevných 700 ms a vedle
letu k území působil uspěchaně.

**Zvýraznění pod myší a výběr.** Okno 1366 × 768, hotové dlaždice. Skript přejel myší mapu
dvakrát úhlopříčně po 6 px a pak čtyřikrát rychle (naměřených asi 4 000 px za sekundu). Každý
řádek jsou čtyři průchody.

| Co jsem zkusil | Medián snímku | Nejdelší snímek ve čtyřech průchodech |
|---|---|---|
| Myš přes parcely na přiblížení 16 | 6,1 ms | 6,5 až 12,2 ms |
| Myš přes parcely na přiblížení 14 | 6,1 ms | 6,4 až 12,4 ms |
| Myš přes parcely na přiblížení 13 | 6,1 ms | 12,3 až 33,2 ms |
| Myš přes parcely na přiblížení 12,3 | 6,1 ms | 12,2 až 24,6 ms |
| Výběr tří parcel po sobě na přiblížení 16 a zavření panelu | 6,1 ms (jednou 15,4 ms) | 12,1 až 24,3 ms |
| Myš přes území v přehledu okresu | 6,1 ms | 12,3 až 32,3 ms |

Žádná dlouhá úloha a prázdná konzole. Ve dvou ze čtyř průchodů prohlížeč po část jedné nebo dvou
zkoušek kreslil snímky po 21 ms místo po 6 ms (jednou na přiblížení 13, jednou při výběru a nad
přehledem). Totéž dělal ve stejném sezení i před touhle změnou, ve většině zkoušek jednoho
ze dvou průchodů, takže to zvýraznění nepřičítám.
