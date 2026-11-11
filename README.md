# Zwiedzak API

REST API aplikacji Android: wspolna publiczna baza miejsc, wpisy prywatne, lista planowanych odwiedzin, zdjecia i oceny. Projekt zawiera teraz wersje PHP przeznaczona do hostingu cPanel. Poprzedni backend Node.js zostaje w repozytorium jako lokalny prototyp.

## PHP na cPanelu

Wymagania:

- PHP 8.1 lub nowsze
- rozszerzenia `PDO` i `pdo_mysql`
- MySQL/MariaDB udostepniony przez hosting
- domena lub subdomena z wlaczonym HTTPS

### Wdrozenie od zera

1. Rozpakuj `zwiedzak-cpanel.zip` do katalogu poza `public_html`, np. `/home/LOGIN/zwiedzak`. Archiwum zawiera tylko pliki potrzebne do wdrozenia PHP, schemat bazy, migracje, dane Wikidata i ten README. Nie zawiera lokalnego `.env`, sekretow, plikow Node.js ani `node_modules`.
2. Wybierz jeden sposob udostepnienia API:
   - **Subdomena (zalecane):** ustaw document root `api.twojadomena.pl` na `/home/LOGIN/zwiedzak/public`. Wtedy adres zdrowia API to `https://api.twojadomena.pl/health`.
   - **Podkatalog domeny (np. `public_html/zwiedzak`):** umiesc tam zawartosc `public/`, a pozostale pliki projektu w sasiednim `/home/LOGIN/zwiedzak`, tak jak opisano w instrukcji nizej. Wtedy adres zdrowia to `https://twojadomena.pl/zwiedzak/health`. `index.php` automatycznie wykryje sasiedni katalog aplikacji, a API obsluzy prefiks `/zwiedzak`.
   Nie ustawiaj document root na katalog projektu ani `php/`, bo kod aplikacji nie powinien byc publiczny.
3. W cPanelu otworz **MySQL Database Wizard**, utworz baze i uzytkownika, przypisz uzytkownikowi wszystkie wymagane uprawnienia do tej bazy. Zapisz pelne nazwy bazy/uzytkownika (z prefiksem cPanel) oraz host MySQL podany przez hosting.
4. W phpMyAdmin wybierz nowa baze i zaimportuj `database/schema-hosting.sql`. To jest pelny schemat dla nowej bazy; nie uruchamiaj na niej ponownie plikow z `database/migrations/`.
5. Utworz plik `.env` w katalogu `/home/LOGIN/zwiedzak` (obok `php/`, a nie w `public/`) i wpisz w nim dane z punktu 3:

   ```text
   DB_HOST=HOST_MYSQL_OD_HOSTINGU
   DB_PORT=3306
   DB_NAME=PELNA_NAZWA_BAZY
   DB_USER=PELNA_NAZWA_UZYTKOWNIKA
   DB_PASSWORD=TWOJE_HASLO_BAZY
   JWT_SECRET=TU_WSTAW_LOSOWY_SEKRET_MINIMUM_32_ZNAKI
   ```

   Wygeneruj wlasny, dlugi `JWT_SECRET`; nie uzywaj wartosci przykladowej. Nie wysylaj `.env` e-mailem ani do publicznego katalogu.
6. Wlacz AutoSSL/HTTPS dla subdomeny. Otworz `https://api.twojadomena.pl/health`; poprawna odpowiedz to `{"status":"ok"}`.
7. (Opcjonalnie) Jesli hosting udostepnia Terminal/SSH, z katalogu projektu uruchom `php php/bin/import-wikidata-castles.php`. Skrypt doda 535 publicznych zamkow z Wikidanych. Jesli Terminal/SSH nie jest dostepny, nie uruchamiaj importera przez publiczny adres URL — zapytaj hosting o dostep do PHP CLI.

W wariancie podkatalogu zachowaj uklad:

```text
/home/LOGIN/
  public_html/
    zwiedzak/       <- zawartosc katalogu public/
  zwiedzak/         <- pozostale pliki projektu, w tym php/ i .env
```

W razie niestandardowego ukladu mozesz ustawic zmienna srodowiskowa `ZWIEDZAK_APP_ROOT` na pelna sciezke katalogu projektu.

Ten plik SQL nie tworzy bazy, bo na hostingu zazwyczaj robi sie to w panelu. Host bazy nie zawsze jest `localhost` — wpisz wartosc podana przez hosting.

Dodaj zmienne srodowiskowe w konfiguracji PHP aplikacji/hostingu:

```text
DB_HOST=<host MySQL podany przez hosting>
DB_PORT=3306
DB_NAME=<pelna nazwa bazy z prefiksem cPanel>
DB_USER=<pelna nazwa uzytkownika z prefiksem cPanel>
DB_PASSWORD=<haslo uzytkownika MySQL>
JWT_SECRET=<losowy sekret minimum 32 znaki>
```

Mozesz zamiast zmiennych `DB_*` ustawic `DATABASE_URL=mysql://USER:PASS@HOST:3306/NAME`. Jesli haslo w URL zawiera znaki specjalne, zakoduj je procentowo; bezpieczniej uzyc osobnych zmiennych `DB_*`. Nie wgrywaj pliku `.env` ani sekretow do katalogu publicznego. Wygeneruj wlasny `JWT_SECRET`; nie uzywaj wartosci przykladowej.

## Uruchomienie lokalne w PHP przez Docker

Wymagany jest uruchomiony Docker Desktop oraz lokalny plik `.env` z `JWT_SECRET` o dlugosci co najmniej 32 znakow. Uruchom z katalogu projektu:

```powershell
docker compose up -d --build
```

Compose uruchamia MySQL oraz PHP 8.3 z `pdo_mysql`; PHP nie musi byc zainstalowany w Windowsie. Sprawdz `http://localhost:3000/health`. Logi PHP: `docker compose logs -f api-php`. Zatrzymanie: `docker compose down` (dane bazy pozostaja w wolumenie). W Android emulatorze uzyj `http://10.0.2.2:3000/health`. Do lokalnych testow przez HTTP aplikacja Android musi zezwalac na cleartext traffic; wdrozone API powinno korzystac z HTTPS.

Do sprawdzenia skladni i testow tokenow w kontenerze:

```powershell
docker compose run --rm --no-deps api-php php -l php/src/Api.php
docker compose run --rm --no-deps api-php php php/tests/run.php
```

## Endpointy

Chronione endpointy wymagaja naglowka `Authorization: Bearer <accessToken>`.

| Metoda | Sciezka | Dostep | Opis |
|---|---|---|---|
| GET | `/` | publiczny | Informacje o API |
| GET | `/health` | publiczny | Kontrola API i polaczenia z baza |
| POST | `/api/v1/auth/register` | publiczny | Rejestracja e-mail/haslo |
| POST | `/api/v1/auth/login` | publiczny | Logowanie, JWT wazny 15 minut |
| GET | `/api/v1/places/search?name=ci` | publiczny / zalogowany dla filtra wizyt | Wyszukiwanie po fragmencie nazwy lub adresu |
| GET | `/api/v1/places/nearby?lat=52.23&lng=21.01&radiusMeters=10000` | publiczny | Zatwierdzone miejsca w okolicy |
| GET | `/api/v1/places/{id}` | publiczny / wlasciciel wpisu prywatnego | Szczegoly i galeria |
| POST | `/api/v1/places` | zalogowany | Dodanie prywatnego miejsca lub publicznej propozycji |
| GET | `/api/v1/me/places?status=planned` | zalogowany | Osobista lista miejsc |
| PUT | `/api/v1/places/{id}/me` | zalogowany | Status osobisty: `planned`, `visited` lub `avoid` |
| POST | `/api/v1/places/{id}/images` | zalogowany | Dodanie adresu zdjecia HTTPS |
| POST | `/api/v1/places/{id}/ratings` | zalogowany | Ocena 1-5, jedna na uzytkownika |
| PATCH | `/api/v1/admin/places/{id}` | administrator | Akceptacja albo odrzucenie propozycji |

Publiczne propozycje wymagaja zatwierdzenia przez administratora. Przy tworzeniu publicznego miejsca API porownuje znormalizowana nazwe i pobliskie miejsca w promieniu 100 m; zwraca `409 POSSIBLE_DUPLICATES` albo `409 NEARBY_PLACES_REQUIRE_CONFIRMATION`. Klient moze ponowic dodawanie z `confirmDistinct: true`, jesli to odrebne miejsce.

Wyszukiwanie obsluguje parametry `name` i `address` (fragment tekstu, bez rozrozniania wielkosci liter), `visited=true|false` oraz `limit` (1–100, domyslnie 50). Mozna laczyc filtry. `visited=true` obejmuje statusy `visited` i `avoid`; `visited=false` obejmuje miejsca bez statusu wizyty i `planned`. Filtr wizyty wymaga tokenu Bearer, bo status jest prywatny dla danego uzytkownika. Przyklady dla instalacji w `/zwiedzak`:

```text
GET https://miejsca.webd.pro/zwiedzak/api/v1/places/search?name=ci
GET https://miejsca.webd.pro/zwiedzak/api/v1/places/search?address=Warszawa
GET https://miejsca.webd.pro/zwiedzak/api/v1/places/search?name=zamek&visited=false
```

W zapytaniu z `visited` dodaj naglowek `Authorization: Bearer TWOJ_TOKEN`. Wyszukiwanie adresu zwraca tylko obiekty, ktore maja zapisany adres.

## Import otwartych danych z Polski

`data/wikidata-polish-castles.json` zawiera 535 zamkow w Polsce z nazwami i wspolrzednymi pobranymi z Wikidata; 294 rekordy maja krotki opis z Wikidata. Dane Wikidata sa udostepniane na licencji CC0 1.0. W bazie kazdy rekord zachowuje identyfikator i link do zrodla, licencje oraz `locationPrecision: approximate`. API zwraca te pola w szczegolach i liscie pobliskich miejsc. Dane sa publiczne i widoczne dla wszystkich, a status uzytkownika (planowane/odwiedzone/unikane) pozostaje prywatny.

Import lokalny (powtarzalny, bez tworzenia duplikatow):

```powershell
docker compose run --rm --no-deps api-php php -l php/bin/import-wikidata-castles.php
docker compose run --rm --no-deps api-php php php/bin/import-wikidata-castles.php
```

Import przez phpMyAdmin: wybierz docelowa baze, otworz zakladke **Import**, wskaż plik `database/import-wikidata-castles.sql` i rozpocznij import. Na nowej bazie najpierw zaimportuj `database/schema-hosting.sql`. Jesli tabele juz istnieja ze starszej wersji, najpierw wykonaj brakujace migracje z `database/migrations/` — obie sa potrzebne do aktualnych pol statusu wizyty i pochodzenia danych. Import dodaje publiczne i zatwierdzone rekordy, zachowuje identyfikatory Wikidata/licencje, pomija bliskie duplikaty o tej samej nazwie i mozna go powtarzac. Tworzy techniczne konto wlasciciela `open-data-import@zwiedzak.invalid` z nieznanym haslem.

Zrodlo: [Wikidata](https://www.wikidata.org/) (CC0 1.0), przez [QLever SPARQL](https://qlever.cs.uni-freiburg.de/api/wikidata). Import obejmuje elementy z polskimi nazwami i wspolrzednymi geograficznymi sklasyfikowane jako zamki lub podklasy zamkow. To nie jest kompletna urzedowa ewidencja zabytkow.

Status wizyty jest osobisty i nie zmienia widoku innych uzytkownikow. Endpoint `nearby` zwraca `visitStatus` oraz `markerColor`: `planned`/`gray` (nieodwiedzone), `visited`/`green` (odwiedzone) lub `avoid`/`red` (odwiedzone, bez planu powrotu). Bez logowania `visitStatus` jest `null`, a kolor domyslny `gray`. Zmiane zapisuje sie przez `PUT /api/v1/places/{id}/me` z body JSON, np. `{"status":"avoid"}`.

Jesli lokalna baza lub hosting ma juz utworzone tabele, wykonaj jednorazowo odpowiednie migracje z `database/migrations/` przed importem danych. Dla cPanel importuj pliki migracji i plik importu danych w phpMyAdmin; dla lokalnego Dockera uzyj `docker compose exec -T db mysql -u root -p"<haslo-root>" zwiedzak < database/migrations/<plik>.sql`.

Aby nadac administratora, wykonaj w bazie:

```sql
UPDATE users SET role = 'admin' WHERE email = 'admin@example.com';
```

## Zdjecia i lokalizacja

Zdjecia w MVP sa przechowywane poza MySQL, a baza zapisuje ich adresy HTTPS. Aplikacja Android pobiera lokalizacje po uzyskaniu zgody systemowej i przesyla wspolrzedne do endpointu `nearby`; API nie przechowuje historii polozenia telefonu.

## Poprzednia wersja Node.js

Pliki TypeScript w `src/` i konfiguracja npm sa pozostawione jako poprzedni lokalny prototyp. Nie sa dolaczane do `zwiedzak-cpanel.zip`; do wdrozenia PHP korzystaj z `public/`, `php/`, `database/schema-hosting.sql` oraz katalogow `data/` i `database/migrations/` dla importu i aktualizacji.
