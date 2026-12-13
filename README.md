# Parcely – okres Jičín

Webová mapa parcel okresu Jičín nad otevřenými daty ČÚZK. Po kliknutí na parcelu se zobrazí
informace o ní. Backend je v čistém PHP bez frameworku, data jsou v SQLite.

> **Stav:** rozpracováno. Hotová je kostra aplikace, kontrola prostředí, import dat z ČÚZK
> do databáze a JSON API; dlaždice a mapa přibývají postupně (viz historie commitů).

## Požadavky

- **PHP 8.2 nebo novější** s rozšířeními `pdo_sqlite`, `xmlreader`, `zip`, `zlib` a `openssl`.
- Nic dalšího: žádný databázový server, žádný Docker. Jen pro spuštění testů je potřeba Composer
  a rozšíření `mbstring` (vyžaduje ho PHPUnit, aplikace sama ne).

Jestli je PHP nastavené správně, ověří příkaz:

```
php bin/console doctor
```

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

Za proxy stačí nastavit proměnnou prostředí `HTTPS_PROXY` ve tvaru `http://server:port`. Tuhle cestu
jsem ale neměl kde vyzkoušet.

## Spuštění

```
php -S localhost:8080 -t public public/index.php
```

Aplikace pak běží na <http://localhost:8080>. Otevírejte právě tuhle adresu, ne `http://127.0.0.1:8080`:
server spuštěný jako `localhost` u mě poslouchal jen na IPv6 a na `127.0.0.1` neodpovídal.

## API

Všechny odpovědi jsou JSON v UTF-8. Souřadnice jsou vždy v pořadí `[zeměpisná délka, šířka]`,
ohraničující obdélníky `[minDélka, minŠířka, maxDélka, maxŠířka]`.

| Adresa | Co vrací |
|---|---|
| `GET /api/parcels/{id}` | detail parcely: parcelní číslo, výměra, katastrální území, obec, druh pozemku a způsob využití (kód i český název), jestli na ní stojí budova, datum poslední změny, definiční bod, ohraničující obdélník, geometrie jako GeoJSON a odkaz do Nahlížení do KN |
| `GET /api/parcels?unit=659541&number=1854` | nejvýš 10 parcel daného katastrálního území, jejichž číslo začíná zadaným textem |
| `GET /api/units` | naimportovaná katastrální území: kód, název, počet parcel, rozsah |
| `GET /api/meta` | rozsah všech dat, počty území a parcel, verze dat a legenda druhů pozemků s barvami |
| `GET /api/health` | jestli backend běží a jestli jsou naimportovaná data |

Chyby mají tvar `{"error": "…"}`: neznámá parcela vrací 404, špatně zadaný parametr 400.
Dokud nejsou naimportovaná žádná data, API odpovídá prázdnými seznamy a nulovými počty.

Vyzkoušet jde přímo v prohlížeči, například <http://localhost:8080/api/parcels/99632534010>.

## Struktura projektu

```
bin/console        vstupní bod pro příkazy z terminálu; tady se skládají objekty dohromady
public/            webový kořen: front controller (index.php) a statické soubory
resources/         seznam katastrálních území okresu a číselníky (druh pozemku, způsob využití)
src/Api/           JSON API (ParcelApi) a číselníky s českými názvy (CodeList)
src/Cli/           příkazy pro bin/console (doctor, import)
src/Domain/        Parcel, CadastralUnit, CadastralUnitOutline – neměnné datové objekty
src/Environment/   kontrola a oprava nastavení PHP
src/Http/          Request, Response, Router a registrace rout (App)
src/Import/        stažení souborů ČÚZK (HttpDownloader), čtení XML (CpxReader), import území (ParcelImporter)
src/Storage/       SQLite: připojení a schéma (Database), zápis a čtení parcel (ParcelRepository)
src/Config.php     cesty k datům na jednom místě
src/autoload.php   načítání tříd (Composer, nebo vlastní PSR-4 loader)
tests/             testy (PHPUnit)
var/               generovaná data: stažené soubory, databáze, dlaždice (není ve verzování)
```

## Testy

```
composer install
vendor/bin/phpunit
```

Testy nechodí na síť: stahování v nich zastupuje třída, která se vůči importu chová jako server ČÚZK.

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
Composer slouží jen pro PHPUnit; bez něj aplikace použije vlastní malý PSR-4 autoloader.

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
Jestli tenhle formát vydrží i generování dlaždic, ukáže až měření.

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
`20261213135629`) vrací `/api/meta` jako verzi dat. Mapa ji později přidá do adres dlaždic, takže
prohlížeč po novém importu nepoužije staré dlaždice z mezipaměti.

**Barvy druhů pozemků jsou v číselníku, ne v JavaScriptu.**
Soubor `resources/land-types.csv` má vedle českého názvu i barvu. Legenda i mapa si je vezmou
z `/api/meta`, takže jsou určené na jediném místě.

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
| Detail parcely, 200 náhodných parcel | 6,7 ms | 22,5 ms | 31,4 ms |
| Hledání podle čísla, 10 různých dotazů | 9,7 ms | 16,8 ms | 20,6 ms |
| `/api/meta`, 10× | 7,4 ms | 14,6 ms | 19,3 ms |
| `/api/units`, 10× | 7,1 ms | 7,5 ms | 17,3 ms |
| `/api/health` (bez databáze), 10× | 6,8 ms | 18,0 ms | 24,2 ms |

Detail parcely je tedy stejně rychlý jako adresa, která na databázi vůbec nesahá: většinu času
tvoří samotné vyřízení požadavku serverem. Před přechodem z režimu WAL byl medián detailu 20,5 ms.
