# Zwiedzak API

REST API aplikacji Android: wspolna publiczna baza miejsc, wpisy prywatne, lista planowanych odwiedzin, zdjecia i oceny. Projekt zawiera teraz wersje PHP przeznaczona do hostingu cPanel. Poprzedni backend Node.js zostaje w repozytorium jako lokalny prototyp.

## PHP na cPanelu

Wymagania:

- PHP 8.1 lub nowsze
- rozszerzenia `PDO`, `pdo_mysql` i `openssl`
- MySQL/MariaDB udostepniony przez hosting
- domena lub subdomena z wlaczonym HTTPS
- konto pocztowe SMTP do wysylania kodow rejestracyjnych

### Wdrozenie od zera

1. Rozpakuj `zwiedzak-cpanel.zip` do katalogu poza `public_html`, np. `/home/LOGIN/zwiedzak`. Archiwum zawiera tylko pliki potrzebne do wdrozenia PHP, schemat bazy, migracje, dane Wikidata i ten README. Nie zawiera lokalnego `.env`, sekretow, plikow Node.js ani `node_modules`.
2. Wybierz jeden sposob udostepnienia API:
   - **Subdomena (zalecane):** ustaw document root `api.twojadomena.pl` na `/home/LOGIN/zwiedzak/public`. Wtedy adres zdrowia API to `https://api.twojadomena.pl/health`.
   - **Podkatalog domeny (np. `public_html/zwiedzak`):** umiesc tam zawartosc `public/`, a pozostale pliki projektu w sasiednim `/home/LOGIN/zwiedzak`, tak jak opisano w instrukcji nizej. Wtedy adres zdrowia to `https://twojadomena.pl/zwiedzak/health`. `index.php` automatycznie wykryje sasiedni katalog aplikacji, a API obsluzy prefiks `/zwiedzak`.
   Nie ustawiaj document root na katalog projektu ani `php/`, bo kod aplikacji nie powinien byc publiczny.
3. W cPanelu otworz **MySQL Database Wizard**, utworz baze i uzytkownika, przypisz uzytkownikowi wszystkie wymagane uprawnienia do tej bazy. Zapisz pelne nazwy bazy/uzytkownika (z prefiksem cPanel) oraz host MySQL podany przez hosting.
4. W phpMyAdmin wybierz nowa baze i zaimportuj `database/schema-hosting.sql`. To jest pelny schemat dla nowej bazy; nie uruchamiaj na niej ponownie plikow z `database/migrations/`.
5. Z katalogu projektu uruchom `composer install --no-dev --prefer-dist --optimize-autoloader`, aby zainstalowac PHPMailer. Jesli hosting nie udostepnia Composera, uruchom polecenie lokalnie i wgraj na hosting takze utworzony katalog `vendor/`.
6. Utworz plik `.env` w katalogu `/home/LOGIN/zwiedzak` (obok `php/`, a nie w `public/`) i wpisz w nim dane z punktu 3 oraz ustawienia SMTP:

   ```text
   DB_HOST=HOST_MYSQL_OD_HOSTINGU
   DB_PORT=3306
   DB_NAME=PELNA_NAZWA_BAZY
   DB_USER=PELNA_NAZWA_UZYTKOWNIKA
   DB_PASSWORD=TWOJE_HASLO_BAZY
   JWT_SECRET=TU_WSTAW_LOSOWY_SEKRET_MINIMUM_32_ZNAKI
   MAIL_HOST=HOST_SMTP
   MAIL_PORT=587
   MAIL_USERNAME=PELNY_ADRES_SKRZYNKI
   MAIL_PASSWORD=HASLO_SKRZYNKI
   MAIL_ENCRYPTION=tls
   MAIL_FROM_ADDRESS=PELNY_ADRES_SKRZYNKI
   MAIL_FROM_NAME=Zwiedzak
   ```

   Dane SMTP znajdziesz u dostawcy poczty. Typowe ustawienia to port `587` z `MAIL_ENCRYPTION=tls` albo port `465` z `MAIL_ENCRYPTION=ssl`. `MAIL_FROM_ADDRESS` powinien byc adresem dozwolonym przez tego dostawce. Wygeneruj wlasny, dlugi `JWT_SECRET`; nie uzywaj wartosci przykladowej. Nie wysylaj `.env` e-mailem ani do publicznego katalogu. Nigdy nie umieszczaj hasla SMTP ani `JWT_SECRET` w aplikacji Android.
7. Wlacz AutoSSL/HTTPS dla subdomeny. Otworz `https://api.twojadomena.pl/health`; poprawna odpowiedz to `{"status":"ok"}`.
8. (Opcjonalnie) Jesli hosting udostepnia Terminal/SSH, z katalogu projektu uruchom `php php/bin/import-wikidata-castles.php`. Skrypt doda 535 publicznych zamkow z Wikidanych. Jesli Terminal/SSH nie jest dostepny, nie uruchamiaj importera przez publiczny adres URL — zapytaj hosting o dostep do PHP CLI.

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
MAIL_HOST=<host serwera SMTP>
MAIL_PORT=587
MAIL_USERNAME=<pelny adres skrzynki>
MAIL_PASSWORD=<haslo do skrzynki>
MAIL_ENCRYPTION=tls
MAIL_FROM_ADDRESS=<zweryfikowany adres nadawcy>
MAIL_FROM_NAME=Zwiedzak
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
| POST | `/api/v1/auth/register` | publiczny | Rozpoczecie rejestracji i wyslanie kodu |
| POST | `/api/v1/auth/register/verify` | publiczny | Potwierdzenie kodu i utworzenie konta |
| POST | `/api/v1/auth/register/resend` | publiczny | Ponowne wyslanie kodu |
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

### Rejestracja dwuetapowa w aplikacji Android

Rejestracja nie tworzy uzytkownika ani tokenu od razu. Kod ma 6 cyfr, jest wazny 10 minut, mozna go wyslac ponownie po 60 sekundach (maksymalnie 5 wysylek na adres w ciagu godziny). Po 5 blednych probach trzeba wyslac nowy kod. Baza przechowuje skrot kodu HMAC, a nie jego jawna wartosc. Istniejace konta pozostaja bez zmian.

1. **Rozpocznij rejestracje** — `POST /api/v1/auth/register`, `Content-Type: application/json`:

   ```json
   {
     "email": "uzytkownik@example.com",
     "password": "co-najmniej-10-znakow"
   }
   ```

   Odpowiedz `202 Accepted`:

   ```json
   {
     "status": "verification_required",
     "expiresIn": 600,
     "resendAfter": 60
   }
   ```

   Ze wzgledow prywatnosci ta sama odpowiedz jest zwracana rowniez wtedy, gdy adres jest juz zajety albo nie mozna teraz wyslac kolejnego kodu. Pokaz ogolny komunikat, np. „Jesli adres moze zostac uzyty, wyslalismy kod. Sprawdz tez folder spam.”

2. **Potwierdz kod** — `POST /api/v1/auth/register/verify`:

   ```json
   {
     "email": "uzytkownik@example.com",
     "code": "004217"
   }
   ```

   Kod musi byc tekstem, aby zachowac zera na poczatku. Odpowiedz `201 Created` zawiera token:

   ```json
   {
     "accessToken": "<JWT>",
     "tokenType": "Bearer",
     "expiresIn": 900
   }
   ```

   Dopiero teraz konto powstaje w `users`; zapisz token bezpiecznie i uzywaj go w naglowku `Authorization: Bearer <accessToken>`.

3. **Wyslij kod ponownie** — `POST /api/v1/auth/register/resend`:

   ```json
   {
     "email": "uzytkownik@example.com"
   }
   ```

   Odpowiedz to samo `202 Accepted`. Przycisk ponownej wysylki w Androidzie powinien pozostac nieaktywny przez 60 sekund od zadania.

Obsluga bledow: `400 INVALID_REQUEST` — bledne dane; `400 INVALID_OR_EXPIRED_CODE` — kod niepoprawny, wygasl lub go nie ma; `409 EMAIL_ALREADY_REGISTERED` — konto powstalo w tym samym czasie; `429 TOO_MANY_CODE_ATTEMPTS` — 5 blednych prob; `503 EMAIL_DELIVERY_FAILED` — problem z konfiguracja lub dostarczeniem poczty. W razie `503` pokaz komunikat o chwilowym problemie i pozwol ponowic rozpoczecie rejestracji. Nie wysylaj danych SMTP z aplikacji Android.

Minimalne modele/interfejs Retrofit (wymagany adapter JSON, np. Kotlin Serialization lub Moshi):

```kotlin
data class RegisterRequest(val email: String, val password: String)
data class VerifyRegistrationRequest(val email: String, val code: String)
data class ResendRegistrationCodeRequest(val email: String)
data class RegistrationStartedResponse(
    val status: String,
    val expiresIn: Int,
    val resendAfter: Int
)
data class AuthResponse(
    val accessToken: String,
    val tokenType: String,
    val expiresIn: Int
)

interface AuthApi {
    @POST("api/v1/auth/register")
    suspend fun register(@Body request: RegisterRequest): Response<RegistrationStartedResponse>

    @POST("api/v1/auth/register/verify")
    suspend fun verifyRegistration(
        @Body request: VerifyRegistrationRequest
    ): Response<AuthResponse>

    @POST("api/v1/auth/register/resend")
    suspend fun resendRegistrationCode(
        @Body request: ResendRegistrationCodeRequest
    ): Response<RegistrationStartedResponse>
}
```

W istniejacej bazie wykonaj jednorazowo migracje `database/migrations/20261113_add_pending_registrations.sql` przed wdrozeniem nowego API. Nowa baza otrzymuje tabele `pending_registrations` z `database/schema-hosting.sql` albo `database/schema.sql`.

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

### Import dworow przez phpMyAdmin

`data/wikidata-polish-manors.json` zawiera 2794 obiekty w Polsce sklasyfikowane w Wikidata jako polskie dwory (klasa `Q16974307`) lub jej podklasy; 387 rekordow ma polski opis. Aby je dodac, w phpMyAdmin wybierz baze Zwiedzaka, otworz **Import**, wybierz `database/import-wikidata-manors.sql` i uruchom import. Nie trzeba ponownie importowac schematu ani zamkow. Skrypt jest powtarzalny, zapisuje obiekty jako publiczne w kategorii `dwor`, zachowuje QID/licencje Wikidata i pomija bliskie duplikaty o tej samej znormalizowanej nazwie.

Klasyfikacje i nazwy pochodza z Wikidata (CC0 1.0), wiec moga zawierac nieprecyzyjne lub blednie sklasyfikowane wpisy; wspolrzedne oznaczone sa jako przyblizone. Sprawdz rekordy po imporcie przed poleganiem na nich.

### Import czeskich zamkow i zabytkow przez phpMyAdmin

`data/wikidata-czech-heritage.json` zawiera 4673 obiekty w Czechach z nazwami, wspolrzednymi i — jesli byly dostepne — czeskimi opisami z Wikidata. Zestaw obejmuje zamki (`zamek`, 2344), dwory (`dwor`, 460), grody/hradiste (`grod`, 336), fortece (`forteca`, 19), stanowiska archeologiczne (`stanowisko_archeologiczne`, 622) i inne miejsca zabytkowe, w tym obiekty z lista UNESCO (`zabytkowe_miejsce`, 892). Rekordy maja link do QID i licencje CC0 1.0.

Aby zaimportowac dane, w phpMyAdmin wybierz baze Zwiedzaka, otworz **Import**, wybierz `database/import-wikidata-czech-heritage.sql` i rozpocznij import. Baza musi juz miec aktualny schemat oraz migracje `20261111` i `20261112`; nie importuj ponownie schematu. Plik mozna uruchamiac ponownie: rekordy sa identyfikowane przez QID, a publiczne wpisy o tej samej znormalizowanej nazwie w odleglosci do 100 m sa pomijane. Dane sa dodawane jako publiczne i zatwierdzone; nie zawieraja zdjec ani statusow odwiedzin.

To migawka Wikidata, a nie kompletna ani urzedowo zweryfikowana ewidencja. Nazwy i klasyfikacje moga byc niepelne lub bledne, a wspolrzedne sa oznaczone jako przyblizone. Do wyodrebnienia Czech uzyto kraju `Q213`, wspolrzednych i filtrow geograficznych; przy braku czeskiej nazwy uzyto angielskiej.

Czeski katalog otwartych danych udostepnia krajowy plik [Kulturni pamatky NPÚ](https://www.pamatkovykatalog.cz/opendata/npu_opendata_KP.csv) na licencji CC BY 4.0 z atrybucja dla Narodniho pamatkoveho ustavu. Plik zawiera adresy i lokalizacje opisowe, ale nie wspolrzedne GPS wymagane przez API, dlatego nie zostal polaczony z tym importem. Strona [hrady-zriceniny.cz](https://www.hrady-zriceniny.cz/) nie zostala uzyta jako zrodlo rekordow, opisow ani zdjec, poniewaz nie znaleziono tam otwartej licencji na ich hurtowe wykorzystanie.

Zrodla uzytego zestawu: [Wikidata](https://www.wikidata.org/) (CC0 1.0), pobrane zapytaniem SPARQL przez [QLever](https://qlever.cs.uni-freiburg.de/api/wikidata).

Import lokalny (powtarzalny, bez tworzenia duplikatow):

```powershell
docker compose run --rm --no-deps api-php php -l php/bin/import-wikidata-castles.php
docker compose run --rm --no-deps api-php php php/bin/import-wikidata-castles.php
```

Import zamkow przez phpMyAdmin: wybierz docelowa baze, otworz zakladke **Import**, wskaż plik `database/import-wikidata-castles.sql` i rozpocznij import. Na nowej bazie najpierw zaimportuj `database/schema-hosting.sql`. Jesli tabele juz istnieja ze starszej wersji, najpierw wykonaj brakujace migracje z `database/migrations/` — obie sa potrzebne do aktualnych pol statusu wizyty i pochodzenia danych. Import dodaje publiczne i zatwierdzone rekordy, zachowuje identyfikatory Wikidata/licencje, pomija bliskie duplikaty o tej samej nazwie i mozna go powtarzac. Tworzy techniczne konto wlasciciela `open-data-import@zwiedzak.invalid` z nieznanym haslem.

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
