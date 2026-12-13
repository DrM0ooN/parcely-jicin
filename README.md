# Parcely – okres Jičín

Webová mapa parcel okresu Jičín nad otevřenými daty ČÚZK. Po kliknutí na parcelu se zobrazí
informace o ní. Backend je v čistém PHP bez frameworku, data jsou v SQLite.

> **Stav:** rozpracováno. Hotová je kostra aplikace a kontrola prostředí; import dat, dlaždice
> a mapa přibývají postupně (viz historie commitů).

## Požadavky

- **PHP 8.2 nebo novější** s rozšířeními `pdo_sqlite`, `xmlreader`, `zip`, `zlib` a `openssl`.
- Nic dalšího: žádný databázový server, žádný Docker. Composer je potřeba jen pro spuštění testů.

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
rozšíření. Existující `php.ini` před úpravou zazálohuje.

## Spuštění

```
php -S localhost:8080 -t public public/index.php
```

Aplikace pak běží na <http://localhost:8080>.

## Struktura projektu

```
bin/console        vstupní bod pro příkazy z terminálu
public/            webový kořen: front controller (index.php) a statické soubory
src/Cli/           příkazy pro bin/console
src/Environment/   kontrola a oprava nastavení PHP
src/Http/          Request, Response, Router a registrace rout (App)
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

### Co mě překvapilo

- Soubor CPX pro jediné katastrální území Jičín má 7,5 MB v ZIPu, ale 239 MB po rozbalení.
  Parcel je v něm 12 307; většinu objemu tvoří jiné prvky (71 646 hranic parcel, 28 555 prvků
  vnitřní kresby). Soubor se proto nesmí načítat celý do paměti, je potřeba proudový parser.
- Souřadnice v souborech EPSG:4258 jsou v pořadí zeměpisná šířka, délka – opačně, než čeká
  většina mapových knihoven.
- Okres Jičín tvoří 240 katastrálních území ve 111 obcích.
