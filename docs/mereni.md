# Měření

Všechna měření k projektu [Parcely – okres Jičín](../README.md) v pořadí, v jakém vznikala.
Shrnutí je v README v části „Výkon ve zkratce“, souvislosti v [podrobném zápisníku](zapisnik.md).

## Import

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

## API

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

## Dlaždice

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

## Mapa v prohlížeči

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

## Celý okres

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
v [zápisníku](zapisnik.md#co-mě-překvapilo).

## Rozšíření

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
