# Zwiedzak API

REST API aplikacji Android: publiczna baza miejsc i ocen, grupowe opisy i zdjecia oraz prywatne wizyty. Projekt zawiera wersje PHP przeznaczona do hostingu cPanel. Poprzedni backend Node.js zostaje w repozytorium jako lokalny prototyp.

## PHP na cPanelu

Wymagania:

- PHP 8.1 lub nowsze
- rozszerzenia `PDO`, `pdo_mysql`, `openssl` i `fileinfo`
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

### Kategorie i lokalny import z Miejsca

Kategorie maja najwyzej dwa poziomy. Lista `/api/v1/categories` zwraca `parentCode`
(`null` dla kategorii glownej). Miejsce przechowuje jeden kod: podkategorii, jesli
ja wybrano, albo kategorii glownej. Starsi klienci nadal moga przesylac pojedynczy
kod. Tworzyc, zmieniac i usuwac kategorie oraz podkategorie moze tylko administrator;
nie mozna usunac kategorii, ktora ma podkategorie lub jest uzywana.
W Androidzie zarzadzanie kategoriami jest dostepne dla administratora w ustawieniach;
formularz miejsca sluzy tylko do wyboru istniejacej kategorii i podkategorii.

Import testuj w odizolowanej lokalnej kopii, nigdy bezposrednio na serwerze.
Zachowaj nienaruszone kopie obu baz i plikow zdjec. Sam import **nie czysci**
bazy: usuniecie istniejacych miejsc i danych od nich zaleznych jest osobna,
nieodwracalna operacja wymagajaca sprawdzonej kopii zapasowej.

1. Odtworz zrodlo jako `miejsca_source` i wybierz osobna kopie docelowej bazy
   Zwiedzaka. Uzytkownik MySQL musi miec dostep do obu baz. Docelowa baza musi
   miec dokladnie jednego administratora.
2. Na starszym schemacie docelowym wykonaj
   `database/migrations/20261226_place_subcategories.sql` (nowe schematy zawieraja
   juz te zmiane). Uruchom `database/import-miejsca.sql` w bazie docelowej.
   Dodaje miejsca z poprawnym GPS jako publiczne, bez historii wizyt; nie przenosi
   prywatnych notatek. Podkategoria zrodlowa 17 „Szlak Cysterski” otrzymuje rodzica
   „Budynek sakralny” zgodnie z decyzja dla analizowanego eksportu.
3. Przed importem Wikidata uruchom `php php/bin/normalize-miejsca-names.php`
   z konfiguracja `DB_*` wskazujaca te sama baze docelowa. To konieczne, aby
   rozpoznawanie duplikatow uzywalo nazw normalizowanych tak jak API.
4. Uruchom kolejno `database/import-wikidata-czech-heritage.sql` i
   `database/import-wikidata-italian-castles-palaces.sql`. Import czeski moze
   aktualizowac istniejace rekordy Wikidata o tych samych identyfikatorach;
   wloski pomija istniejace identyfikatory.
5. Sprawdz raport pominietych miejsc bez GPS, klasyfikacje i liczby danych.
   Importy nie lacza wszystkich mozliwych duplikatow miedzy zrodlami.
   Przeniesienie wyniku na serwer wymaga osobnego sprawdzenia aktualnosci kopii,
   zdjec i kopii zapasowej oraz potwierdzenia uzytkownika.

## Endpointy

Chronione endpointy wymagaja naglowka `Authorization: Bearer <accessToken>`.

| Metoda | Sciezka | Dostep | Opis |
|---|---|---|---|
| GET | `/` | publiczny | Informacje o API |
| GET | `/health` | publiczny | Kontrola API i polaczenia z baza |
| POST | `/api/v1/auth/register` | publiczny | Rozpoczecie rejestracji i wyslanie kodu |
| POST | `/api/v1/auth/register/verify` | publiczny | Potwierdzenie kodu i utworzenie konta |
| POST | `/api/v1/auth/register/resend` | publiczny | Ponowne wyslanie kodu |
| POST | `/api/v1/auth/login` | publiczny | Logowanie, JWT ważny 2 godziny |
| POST | `/api/v1/auth/password-reset` | publiczny | Prośba o kod resetowania hasła |
| POST | `/api/v1/auth/password-reset/confirm` | publiczny | Ustawienie nowego hasła po podaniu kodu |
| POST | `/api/v1/me/password` | zalogowany | Zmiana hasła po podaniu obecnego |
| GET, POST | `/api/v1/groups` | zalogowany | Lista grup i utworzenie grupy |
| GET | `/api/v1/groups/{id}/contents` | wlasciciel grupy | Liczba miejsc, zdjec, innych czlonkow i aktywnych zaproszen oraz `hasData` |
| POST | `/api/v1/groups/{id}/clear` | wlasciciel grupy | Czyszczenie grupy z zachowaniem danych wlasciciela |
| DELETE | `/api/v1/groups/{id}` | wlasciciel grupy | Usuniecie grupy; dla niepustej wymagane `?confirmNonEmpty=true` |
| GET | `/api/v1/groups/{id}/members` | wlasciciel grupy | Lista czlonkow i ich adresow e-mail |
| DELETE | `/api/v1/groups/{id}/members/{userId}` | wlasciciel grupy | Usuniecie czlonka |
| POST | `/api/v1/groups/{id}/invitations` | wlasciciel grupy | Jednorazowy link zaproszenia |
| POST | `/api/v1/group-invitations/preview` | zalogowany | Sprawdzenie zaproszenia |
| POST | `/api/v1/group-invitations/accept` | zalogowany | Przyjecie zaproszenia |
| POST | `/api/v1/groups/{id}/members/{userId}/message` | wlasciciel grupy | Wyslanie wiadomosci e-mail do czlonka |
| GET | `/api/v1/categories` | publiczny | Lista kategorii miejsc |
| GET | `/api/v1/me` | zalogowany | Aktualna rola konta |
| POST | `/api/v1/admin/categories` | administrator | Dodanie kategorii |
| PATCH | `/api/v1/admin/categories/{code}` | administrator | Zmiana nazwy kategorii |
| DELETE | `/api/v1/admin/categories/{code}` | administrator | Usuniecie nieuzywanej kategorii |
| GET | `/api/v1/places/search?name=ci` | publiczny / zalogowany dla filtra wizyt | Wyszukiwanie po fragmencie nazwy lub adresu |
| GET | `/api/v1/places/nearby?lat=52.23&lng=21.01&radiusMeters=10000` | publiczny / zalogowany dla `mine=true` | Zatwierdzone miejsca w okolicy; `radiusMeters` 100–300000 (np. 100000, 200000, 300000), `limit` do 100 |
| GET | `/api/v1/places/catalog?limit=1000&cursor=<uuid>&since=<ISO-8601>` | publiczny / zalogowany dla aktywnej grupy | Pobranie pelnego, stronicowanego katalogu do lokalnej bazy offline |
| GET | `/api/v1/places/{id}` | publiczny / wlasciciel | Szczegoly i galeria |
| POST | `/api/v1/places` | zalogowany | Dodanie miejsca publicznego |
| PATCH | `/api/v1/places/{id}` | czlonek grupy | Edycja danych miejsca i osobistego statusu wizyty |
| GET | `/api/v1/me/places?status=planned` | czlonek grupy | Miejsca grupy i osobista lista miejsc |
| GET | `/api/v1/sync/capabilities` | czlonek grupy | Wersja obslugiwanych zabezpieczen synchronizacji |
| PUT | `/api/v1/places/{id}/me` | czlonek grupy | Status osobisty: `planned`, `visited` lub `avoid` |
| GET | `/api/v1/places/{id}/visits` | zalogowany | Prywatna historia wlasnych wizyt |
| POST | `/api/v1/places/{id}/images` | czlonek grupy | Przeslanie zdjecia do grupy |
| GET | `/api/v1/images/{id}` | czlonek grupy | Pobranie zdjecia grupy |
| DELETE | `/api/v1/images/{id}` | autor zdjecia lub wlasciciel grupy | Trwale usuniecie zdjecia grupy |
| POST | `/api/v1/places/{id}/ratings` | czlonek grupy | Publiczna ocena 1-5, jedna na uzytkownika |
| PATCH | `/api/v1/admin/places/{id}` | administrator | Akceptacja albo odrzucenie propozycji |

### Synchronizacja offline

Android powinien pobierac katalog przez `GET /api/v1/places/catalog`, najpierw z domyslnym `limit=1000`, a potem dopisywac kolejne strony z `nextCursor`. Podajemy do kolejnego zapytania ostatnia zwrocona wartosc `nextCursor`, np. `?limit=1000&cursor=<uuid>`. Gdy `complete=true` lub `nextCursor=null`, pobieranie zostalo zakonczone i lokalna baza powinna zostac atomowo zastąpiona nowym snapshotem.

Paginowany endpoint zwraca wszystkie publiczne i zatwierdzone obiekty, ich nazwy, opis, adres, kategorie, GPS, udogodnienia, zrodlo, oceny, miniaturę oraz czas aktualizacji. Po zalogowaniu i przeslaniu `X-Group-Id` zwraca dodatkowo osobisty status wizyty i opis z aktywnej grupy. Pole `since` przyjmuje datę ISO 8601 i ogranicza wynik do miejsc zaktualizowanych od tego czasu; ze względu na spójność aplikacji pierwszy pełny sync powinien przebiegac bez `since`, a kolejne pełne synchronizacje powinny zastępować lokalny katalog. Widoczność i usunięcie obiektu są uwzględnione dopiero przez pełny snapshot.

Odpowiedź katalogu zawiera również `total` — całkowitą liczbę publicznych i zatwierdzonych miejsc. Android używa jej do obliczenia procentu pobrania, np. `count / total * 100`.

Android wyszukuje w pobranym katalogu bez ograniczenia promieniem i bez limitu wynikow; promien dotyczy mapy. Po zalogowaniu synchronizacja pobiera takze `GET /api/v1/me/places` dla aktywnej grupy, aby filtr „Tylko moje” dzialal lokalnie. Dane grup sa przechowywane oddzielnie. Ustawienia pokazuja date ostatniej zakonczonej synchronizacji katalogu. Po aktualizacji aplikacji nalezy ponownie pobrac katalog.

Po wygasnieciu sesji lub restarcie aplikacja moze wyswietlic ostatni lokalny profil i wczesniej pobrane dane jego grupy bez tokenu. Jawne wylogowanie ukrywa profil; ponowne logowanie jest wymagane do synchronizacji. Profil i dane grupy sa przypisane do adresu serwera, konta i grupy. Oceny oraz status i wizyte mozna zapisac lokalnie z ekranu szczegolow i automatycznie wyslac po zalogowaniu i odzyskaniu polaczenia. Zapis wizyty wymaga wczesniej pobranej liczby wizyt; status odwiedzony zapisuje nowa wizyte z czasem urzadzenia. Oczekujacy status jest widoczny na ekranie szczegolow, ale nie jest jeszcze uwzgledniany na listach i w filtrach, a historia wizyt wymaga polaczenia. Pozostale zapisy, w tym tworzenie i edycja miejsc oraz zdjecia, nadal wymagaja polaczenia; obsluga rozstrzygania konfliktow nie jest jeszcze gotowa.

#### Bezpieczne ponawianie zapisow

Przed wdrozeniem API na istniejacej bazie wykonaj kopie zapasowa i migracje
`database/migrations/20261226_sync_operations.sql`. Nowe schematy zawieraja tabele.
Opcjonalny naglowek `Idempotency-Key` (UUID malymi literami) obsluguja tworzenie
i edycja miejsca, zapis statusu wizyty, oceny i zdjecia. Dla tej samej operacji
i tych samych danych ponowienie zwraca pierwotna odpowiedz bez ponownego zapisu.
Ten sam klucz z innymi danymi lub grupa zwraca `409 IDEMPOTENCY_KEY_REUSED`.
Klucz jest zwiazany z uzytkownikiem, a dostep do grupy jest sprawdzany takze
przy ponowieniu. Bez naglowka zachowanie API sie nie zmienia. Nie usuwaj rekordow
`sync_operations`, dopoki klienci moga ponawiac oczekujace operacje.

Przed wyslaniem kolejki klient musi sprawdzic `GET /api/v1/sync/capabilities`
z tokenem i `X-Group-Id`. Wersja 1 zwraca `idempotency`, `conflictDetection`
i `offlineVisitTime` rowne `true`; brak endpointu lub wymaganej funkcji oznacza,
ze zmian nie wolno automatycznie wysylac. Sama migracja nie aktualizuje kodu API.

Katalog, lista moich miejsc i szczegoly zwracaja `visitCount` (liczbe prywatnych
wizyt uzytkownika) oraz `myRating` (wlasna ocene lub `null`). Anonimowo oba pola
sa `null`. Do edycji miejsca klient moze dolaczyc obiekt `syncBase` ze wszystkimi
zmienianymi polami i ich wartosciami sprzed edycji. Dla zmiany statusu nalezy
dodatkowo podac `visitStatus` i `visitCount`; dla zapisu oceny nalezy podac
`myRating`. Przykladowo `PUT /api/v1/places/{id}/me` moze otrzymac
`{"status":"visited","syncBase":{"visitStatus":"planned","visitCount":0}}`.
Serwer porownuje wartosci w transakcji; roznice zwraca jako `409 SYNC_CONFLICT`
z polami `base` i `current`, bez zapisywania zadnej czesci zmiany. Po decyzji
uzytkownika klient musi przygotowac nowy stan bazowy i ponowic operacje.

Tworzenie miejsca, edycja i zapis statusu akceptuja opcjonalne `visitedAt`
w UTC, np. `2026-12-26T14:30:45.123Z`, gdy operacja zapisuje nowa wizyte.
Wczesniejsza data pozostaje w historii, ale `lastVisitedAt` nadal wskazuje
najnowsza wizyte. Bez tego pola uzywany jest aktualny czas serwera.

Android może zapisywac odpowiedź w Room/SQLite i pobierac `thumbnailUrl` do lokalnej pamięci po udanym połaczeniu. Przy braku sieci aplikacja musi odczytywac wyłącznie dane i miniatury zapisane lokalnie.

### Odzyskiwanie i zmiana hasła

Przed wdrożeniem na istniejącej bazie wykonaj jej kopię i jednorazowo uruchom w phpMyAdmin `database/migrations/20261222_password_reset.sql`, a następnie wgraj nowe pliki API. Nie importuj ponownie całego schematu na istniejącą bazę. Nowe bazy zawierają już tę zmianę.

Wymagana jest działająca konfiguracja SMTP. Android dopuszcza żądania przez HTTP, ale hasła i kody przesyłane w ten sposób mogą zostać przechwycone. Przed korzystaniem z rzeczywistych kont skonfiguruj prawidłowy certyfikat HTTPS i ustaw adres HTTPS API w aplikacji. Hasła nie są wysyłane e-mailem.

`POST /api/v1/auth/password-reset` przyjmuje `{"email":"..."}` i zawsze zwraca ogólne potwierdzenie, także dla nieistniejącego konta. Dla istniejącego konta serwer wysyła kod ważny 10 minut; można żądać kodu co najmniej co 60 sekund, najwyżej 5 razy na godzinę. Po 5 błędnych próbach potrzebny jest nowy kod. Błędy SMTP są zapisywane w logu serwera bez ujawniania, czy konto istnieje.

`POST /api/v1/auth/password-reset/confirm` przyjmuje `{"email":"...","code":"123456","newPassword":"..."}`. Kod jest jednorazowy. Zalogowany użytkownik może również wywołać `POST /api/v1/me/password` z `{"currentPassword":"...","newPassword":"..."}`. Nowe hasło musi mieć 10–128 znaków. Obie operacje unieważniają istniejące tokeny; po zmianie należy zalogować się ponownie.

### Grupy i prywatnosc

Zalogowana osoba moze nalezec do wielu grup i wybiera aktywna grupe w aplikacji. Pierwsza grupe mozna zalozyc przez `POST /api/v1/groups` z `{"name":"Nazwa"}` albo dolaczyc przez zaproszenie. Wlasciciel moze wyslac zaproszenie, usunac czlonka i wyslac mu wiadomosc przez skonfigurowany SMTP; usuniecie wlasciciela nie jest obslugiwane.

Nazwy grup sa globalnie unikalne, bez rozrozniania wielkosci liter zgodnie z kolacja bazy; zajeta nazwa zwraca `409 GROUP_NAME_TAKEN`. Przed usunieciem grupa jest sprawdzana przez `GET /api/v1/groups/{id}/contents`. Sama obecnosc wlasciciela nie oznacza danych, ale miejsca, zdjecia, inni czlonkowie i niewykorzystane, wazne zaproszenia juz tak. Niepusta grupa wymaga dwoch potwierdzen w Androidzie. Serwer ponownie sprawdza zawartosc: usuniecie bez `confirmNonEmpty=true` zwroci `409 GROUP_NOT_EMPTY`, jesli grupa przestala byc pusta.

Wlasciciel moze wyczyscic grupe: pozostaja on sam, miejsca z jego osobistej listy, ich grupowe opisy oraz zdjecia dodane przez niego do tych miejsc. Pozostali czlonkowie, zaproszenia, inne powiazania miejsc i zdjecia sa usuwane z grupy. Usuniecie grupy usuwa wszystkie jej powiazania, opisy i zdjecia. Konta, publiczne miejsca, oceny i osobiste wizyty pozostaja. Lokalne pliki usuwanych zdjec sa kasowane; zewnetrznych plikow API nie kontroluje. Jesli po zmianie bazy nie uda sie usunac pliku, API zglasza `500 GROUP_IMAGE_CLEANUP_FAILED`, z `groupDeleted` wskazujacym czy grupe usunieto, a szczegoly zapisuje w logu serwera; plik nalezy usunac recznie. Nie ponawiaj operacji w ciemno.

Na istniejacej bazie po migracji grup wykonaj `database/migrations/20261202_group_management.sql`. Przed migracja wykonaj kopie bazy i zdjec, wylacz API i sprawdz duplikaty nazw zapytaniem `SELECT name, COUNT(*) FROM travel_groups GROUP BY name HAVING COUNT(*) > 1`; przed importem nadaj duplikatom rozne nazwy. Migracja tworzy unikalny indeks i zmienia klucz migracji dawnych danych tak, aby usuniecie grupy nie powodowalo ponownego importu. Migracje mozna ponowic po przerwaniu; nie jest potrzebna na nowej bazie z aktualnym schematem.

Tworzenie zaproszenia zwraca jednorazowy link `zwiedzak://invite/<token>` wazny 7 dni. Przekazuj go tylko zaufanej osobie: kazdy posiadacz moze przyjac zaproszenie po zalogowaniu. Android obsluguje otwarcie linku lub wklejenie go na ekranie grup. `POST /api/v1/group-invitations/preview` i `POST /api/v1/group-invitations/accept` przyjmuja `{"token":"<token>"}`; przyjecie zuzywa link. Nie zapisuj linkow w publicznych logach ani nie publikuj ich.

Zadania dotyczace grupowych miejsc i zdjec musza oprocz tokenu zawierac `X-Group-Id: <id aktywnej grupy>`. API sprawdza czlonkostwo przy kazdym zadaniu; usuniety czlonek traci dostep (`403 GROUP_ACCESS_DENIED`). Odczyty anonimowe pokazuja katalog bez danych grupy. Dodawanie i edycja miejsca, zapis wizyty, ocenianie, przesylanie i pobieranie zdjec oraz `/me/places` wymagaja aktywnej grupy (`400 GROUP_REQUIRED`).

Nazwy, kategorie, GPS, adresy, nocleg i jedzenie sa publiczne; edycja tych pol jest widoczna wszystkim. Nowy opis i zdjecia sa widoczne tylko w aktywnej grupie. Wczesniej opublikowane opisy pozostaja publiczne. Wysylaj tylko zmienione pola `PATCH`, by nie nadpisac zmian innych osob; `{"addToGroup":true}` dodaje miejsce do grupy bez zmiany jego pol. Oceny sa publiczne. Status i historia wizyt naleza do uzytkownika i sa takie same w jego grupach; inni ich nie widza. Filtr „Tylko moje” laczy miejsca aktywnej grupy z osobista lista uzytkownika.

Pierwsze utworzenie wlasnej grupy kopiuje do niej wczesniejsze osobiste opisy, powiazania miejsc i zdjecia zapisane w chwili migracji. Przyjecie zaproszenia niczego nie przenosi; dane dodane pozniej w innej grupie nie sa automatycznie kopiowane. Dawne osobiste wersje publicznych pol pozostaja w bazie do przegladu, ale nie sa automatycznie publikowane ani pokazywane. Wizyty pozostaja przy uzytkowniku. Migracja nie usuwa danych.

**Bezpieczenstwo:** uzywaj HTTPS przed korzystaniem z prawdziwych kont, zdjec lub zaproszen. Obecny HTTP sluzy jedynie testom fikcyjnych danych i moze ujawnic haslo, token oraz link zaproszenia. Link `zwiedzak://` jest obslugiwany przez aplikacje Android i moze zostac przechwycony przez inna aplikacje rejestrujaca ten sam schemat; przed rzeczywistym uzyciem skonfiguruj zweryfikowane HTTPS App Links.

### Kategorie miejsc

Kategorie mogą mieć podkategorie. Pole `parentCode` zwracane przez
`GET /api/v1/categories` wskazuje kategorię nadrzędną. Na istniejącej bazie
jednorazowo wykonaj `database/migrations/20261226_place_subcategories.sql`
przed wdrożeniem nowego API.

`GET /api/v1/categories` nie wymaga logowania i zwraca kategorie zapisane w tabeli `place_categories`, np.:

```json
{
  "items": [
    { "code": "dwor", "name": "Dwór" },
    { "code": "zamek", "name": "Zamek" },
    { "code": "inne", "name": "Inne" }
  ]
}
```

To tylko fragment listy. Android powinien pobierac pelna liste, wyswietlac `name`, a przy tworzeniu miejsca wysylac wybrane `code` w polu `category`, np. `"category": "inne"`. Kolejnosc ustala API, a `inne` jest na koncu. Domyslne kategorie obejmuja zamek, dwor, grod, fortece, stanowisko archeologiczne, miejsce zabytkowe i Inne. Migracja dopisuje rowniez pozostale wartosci kategorii juz istniejace w miejscach; dla nich poczatkowa nazwa jest taka sama jak kod.

Retrofit:

```kotlin
data class PlaceCategory(val code: String, val name: String)
data class CategoriesResponse(val items: List<PlaceCategory>)

interface CategoriesApi {
    @GET("api/v1/categories")
    suspend fun categories(): Response<CategoriesResponse>
}
```

Zalogowany administrator znajdzie zarzadzanie kategoriami w profilu konta w Androidzie. `POST /api/v1/admin/categories` i `PATCH /api/v1/admin/categories/{code}` przyjmuja `{"name":"Muzeum"}`. Kod nowej kategorii jest generowany przez API i pozostaje stalym identyfikatorem; zmiana nazwy dotyczy wszystkich miejsc we wszystkich grupach. `DELETE` zwraca `409 CATEGORY_IN_USE`, jezeli kategoria wystepuje w dowolnym miejscu lub zachowanych historycznych danych osobistych. Klucze obce chronia te zaleznosci rowniez przy rownoleglych zapisach. Nie mozna juz zapisywac nieznanych kategorii: stare aplikacje wysylajace wartosci spoza listy otrzymaja blad 400. Starsze importy wymagaja, by uzywane przez nie kody kategorii istnialy w tabeli.

Na istniejacej bazie wykonaj kopie bazy i zdjec, wylacz API oraz importy, zastosuj wszystkie zalegle migracje (w tym `20261116_add_place_categories.sql`, migracje grup i `20261202_group_management.sql`), a potem jednorazowo `database/migrations/20261203_category_administration.sql`. Migracja dopisuje brakujace kody z miejsc i historycznych danych, zachowuje istniejace nazwy i dodaje klucze obce. Jest jednorazowa: po przerwaniu sprawdz, ktore operacje ALTER zostaly wykonane, zanim wznowisz pozostale. Przed nia sprawdz `SELECT email FROM users WHERE role = 'admin'`; jezeli jest wiecej niz jeden administrator, najpierw ustal i recznie zmien role pozostalych. Indeks dopuszcza najwyzej jednego administratora. Po migracji wgraj aktualny `php/src/Api.php` i nowa aplikacje. Nowa baza otrzymuje aktualny schemat z `database/schema-hosting.sql` lub `database/schema.sql`. Uprawnienia administratora sa sprawdzane w bazie przy kazdym zadaniu administracyjnym, takze dla wczesniej wydanych tokenow.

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
     "expiresIn": 7200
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

### Dodawanie miejsca ze zdjeciami w Androidzie

Formularz moze pozwolic wybrac kilka zdjec z galerii lub zrobic je aparatem, ale API zapisuje miejsce i kazde zdjecie osobnym zadaniem:

1. Zalogowany uzytkownik wysyla `POST /api/v1/places` z naglowkami `Authorization: Bearer <accessToken>`, `X-Group-Id: <groupId>` i `Content-Type: application/json`, np.:

   ```json
   {
     "name": "Zamek",
     "category": "zamek",
     "latitude": 50.06,
     "longitude": 19.94,
     "description": "Opis miejsca",
     "address": "Adres",
     "hasAccommodation": false,
     "hasFood": false,
     "visibility": "public"
   }
   ```

   Po `201 Created` odpowiedz ma postac `{"id":"<placeId>","status":"approved","visibility":"public"}`. Miejsce jest od razu widoczne publicznie, ale jego nowy opis jest widoczny tylko w aktywnej grupie; `visibility` mozna pominac, ale `private` jest odrzucane. Formularz nie wymaga wstepnego potwierdzenia odrebnosci miejsca. Przy `409 POSSIBLE_DUPLICATES` lub `NEARBY_PLACES_REQUIRE_CONFIRMATION` pokaz kandydatow i nie wysylaj zdjec, dopoki miejsce nie zostanie utworzone; po potwierdzeniu przez uzytkownika mozna ponowic tworzenie z `confirmDistinct: true`. Zmiana danych formularza wymaga ponownego sprawdzenia duplikatow.

2. Po otrzymaniu `placeId` aplikacja wysyla kazde zdjecie osobno do `POST /api/v1/places/{placeId}/images`. Kazde zadanie ma token, `X-Group-Id`, pole pliku `image` i opcjonalny `caption`, jak opisano ponizej. Zapisz identyfikator miejsca i wynik kazdej wysylki, aby moc pokazac postep i ponowic tylko zdjecia bez potwierdzonego sukcesu.

Zapis nie jest transakcja: jesli wyslanie zdjecia sie nie powiedzie, miejsce i poprzednie zdjecia pozostaja zapisane. Nie tworz ponownie miejsca tylko dlatego, ze zdjecie sie nie wyslalo. Przy zerwaniu polaczenia odpowiedz mogla zaginac po zapisaniu zdjecia. Ponowienie jest bezpieczne tylko z tym samym `Idempotency-Key` uzytym podczas pierwszej proby; bez niego moze utworzyc duplikat. Autor moze sprawdzic swoja galerie przez `GET /api/v1/places/{placeId}` z tokenem.

Android powinien zachowac dostep do wybranych URI na czas wysylki lub ponowienia (uprawnienie trwale, jesli udostepnia je wybrany mechanizm, albo prywatna kopia w aplikacji). Jesli miejsce utworzono, a wysylka jest niepelna, pokaz ten stan uzytkownikowi.

### Wlasne wizyty i checkbox „Oznacz jako odwiedzone”

Historia jest prywatna dla zalogowanego uzytkownika. Checkboxy wizyty w formularzu nowego miejsca sa domyslnie niezaznaczone. W `POST /api/v1/places` dolacz pole logiczne `visited`:

- `"visited": false` zapisuje miejsce na osobistej liscie jako `planned`, bez tworzenia wizyty.
- `"visited": true` zapisuje status `visited` i jedna wizyte z aktualna data i czasem serwera.
- Pominiecie `visited` dodaje miejsce do osobistej listy jako `planned`, bez tworzenia wizyty.
- Zaznaczenie „Nie wracam” zaznacza tez odwiedziny; wyslij `"visited": true` i `"visitStatus": "avoid"`. Serwer zapisuje jeden wpis wizyty i zwraca `visitStatus` oraz `lastVisitedAt`. Mozna tez wyslac samo `visitStatus` (`planned`, `visited` lub `avoid`); jesli oba pola sa obecne, musza byc zgodne.

Nowy wariant wymaga aktualnego API. Aplikacja sprawdza odpowiedz i ostrzega, jesli serwer nie potwierdzi statusu `avoid` i daty. Miejsce moglo juz zostac utworzone, wiec nie nalezy automatycznie ponawiac jego dodawania.

Przyklad odpowiedzi `201` dla `"visited": true`:

```json
{
  "id": "<placeId>",
  "status": "approved",
  "visibility": "public",
  "visitStatus": "visited",
  "lastVisitedAt": "2026-11-16T14:30:25.123456Z"
}
```

`status` dotyczy zatwierdzenia miejsca; `visitStatus` jest osobistym statusem wizyty. Dla `"visited": false` odpowiedz zawiera `"visitStatus": "planned"` i `"lastVisitedAt": null`. W formularzu edycji ustaw checkbox jako zaznaczony dla `visitStatus` rownego `visited` lub `avoid`, a niezaznaczony dla `planned` lub `null`.

Przy zapisie formularza albo nacisnieciu przycisku „Oznacz jako odwiedzone” wyslij:

```http
PUT /api/v1/places/{placeId}/me
Authorization: Bearer <accessToken>
X-Group-Id: <groupId>
Content-Type: application/json

{"status":"visited"}
```

Odpowiedz `200` zawiera `placeId`, `status` i `lastVisitedAt`. **Kazdy zapis `visited` dopisuje kolejna wizyte**, nawet gdy checkbox byl juz zaznaczony; `avoid` rowniez zapisuje wizyte. Aby zachowac status `avoid` przy zapisie kolejnej wizyty, wyslij `avoid`. Odznaczenie zapisuje `{"status":"planned"}` i nie usuwa wczesniejszej historii ani daty ostatniej wizyty. Nie wysylaj tego zadania automatycznie przy samym otwarciu formularza.

Kazdy nowy zapis `visited`/`avoid` dodaje zdarzenie. Automatyczne ponowienie po zerwanym polaczeniu jest bezpieczne tylko z tym samym `Idempotency-Key` uzytym podczas pierwszej proby. Bez klucza przy nieznanym wyniku sprawdz historie i popros uzytkownika o decyzje przed ponowieniem. Sam zapis statusu nie zmienia danych miejsca; do ich edycji sluzy opisany ponizej `PATCH /api/v1/places/{id}`.

`lastVisitedAt` zwracaja tez szczegoly miejsca, wyszukiwanie, lista pobliskich miejsc i `GET /api/v1/me/places`. Daty sa w UTC, w ISO 8601 z `Z` i mikrosekundami; aplikacja moze wyswietlic je w lokalnej strefie. Pole jest `null`, jesli brak zapisanej daty albo zadanie jest anonimowe. Statusy ustawione przed ta zmiana zostaja zachowane, ale nie odtwarzamy z nich nieznanych dat wizyt.

Historia: `GET /api/v1/places/{placeId}/visits?limit=50&offset=0` z tokenem. Zwraca tylko wizyty tego uzytkownika, od najnowszej:

```json
{
  "items": [{"id":"<visitId>","visitedAt":"2026-11-16T14:30:25.123456Z"}],
  "limit": 50,
  "offset": 0,
  "hasMore": false
}
```

`limit` wynosi 1–100 (domyslnie 50), `offset` jest nieujemny (maksymalnie 1000000). Dla kolejnej strony zwieksz `offset` o `limit`. Brak logowania zwraca `401`, brak dostepu do miejsca `404`. Nowe wizyty dodane podczas stronicowania moga przesunac wyniki.

Na istniejacej bazie wykonaj w phpMyAdmin `database/migrations/20261116_add_place_visits.sql` przed wgraniem nowego `php/src/Api.php`. Migracja nie zmienia istniejacych statusow ani nie uzupelnia historycznych dat. Nowa baza otrzymuje tabele `place_visits` z aktualnego schematu.

### Edycja miejsca w Androidzie

Po wyborze miejsca otwieraja sie szczegoly tylko do odczytu, z galeria i nawigacja. Zalogowany uzytkownik otwiera formularz przyciskiem „Edytuj miejsce”; tam moze tez dodac zdjecie, ocenic miejsce lub zapisac kolejna wizyte. Dwie ostatnie czynnosci wykonuja sie osobno i wymagaja potwierdzenia, ze niezapisane zmiany formularza nie zostana zapisane.

1. Z listy wybierz `placeId`. Pobierz `GET /api/v1/places/{placeId}` z tokenem i `X-Group-Id` i wypelnij formularz. Uzytkownik widzi opis i zdjecia aktywnej grupy oraz swoj status wizyty. `canEdit` jest `true` dla zalogowanego czlonka z wybrana grupa.
2. Do comboboxa dat pobierz `GET /api/v1/places/{placeId}/visits?limit=50&offset=0` z tokenem. Wyswietl `items[].visitedAt` od najnowszej, przeliczajac UTC na lokalna strefe; jesli `hasMore` jest `true`, pobierz kolejne strony. Lista jest tylko do odczytu i zawiera wylacznie wizyty zalogowanego uzytkownika. Przy braku wizyt wyswietl pusta liste.
3. Checkbox „Oznacz jako odwiedzone” ustaw na podstawie `visitStatus`: `visited` albo `avoid` oznacza zaznaczony; `planned` albo `null` — niezaznaczony. Checkbox „Nie wracam” jest zaznaczony dla `avoid`. Zaznaczenie go zaznacza tez odwiedziny; odznaczenie pozostawia status `visited`, a odznaczenie odwiedzin ustawia `planned`.
4. Zalogowany uzytkownik zapisuje zmiany `PATCH /api/v1/places/{placeId}`, z naglowkami `Authorization: Bearer <accessToken>`, `X-Group-Id: <groupId>` i `Content-Type: application/json`. Przykladowy formularz:

   ```json
   {
     "name": "Zamek po zmianie",
     "category": "zamek",
     "description": "Nowy opis",
     "address": null,
     "latitude": 50.06,
     "longitude": 19.94,
     "hasAccommodation": false,
     "hasFood": true,
     "visibility": "public",
     "visited": true
   }
   ```

`PATCH` przyjmuje takze tylko wybrane pola: pominiete pozostaja bez zmian. `description` i `address` mozna wyczyscic przez `null`; pozostale pola danych musza miec poprawne wartosci jak przy dodawaniu. Kategorie pobierz z `GET /api/v1/categories`. `visibility` mozna pominac albo podac `public`; `private` i `applyToShared: true` sa odrzucane. `status` zatwierdzenia, wlasciciel, dane zrodla i istniejace zdjecia nie sa edytowane tym endpointem.

`visited: true` dopisuje jedna nowa wizyte i ustawia osobisty status `visited`; `false` ustawia `planned`, zachowujac historie. Pominiecie `visited` pozostawia status i historie bez zmian. Edycja danych i zapis tej wizyty sa jedna transakcja. Jesli formularz wysyla `visited` w `PATCH`, **nie wysylaj dodatkowo `PUT /me` dla tego samego zapisu** — utworzyloby to druga wizyte. Odpowiedz `200` zawiera `id`, `status`, `visibility`, a jesli przekazano `visited`, takze `visitStatus` i `lastVisitedAt`. Po zapisaniu odswiez szczegoly i historie. Ponowienie `PATCH` z `visited: true` po nieznanej odpowiedzi moze dodac duplikat wizyty.

Zamiast `visited` mozna przekazac `visitStatus` o wartosci `planned`, `visited` albo `avoid`; nie wolno podawac obu pol jednoczesnie. Przejscie z `planned` lub braku statusu do `visited` albo `avoid` dopisuje jedna wizyte. Zmiana miedzy `visited` i `avoid`, ponowne ustawienie tego samego statusu lub zmiana na `planned` nie dopisuje wizyty. Odpowiedz zawiera `visitStatus` i `lastVisitedAt`, a zmiana jest zapisywana w tej samej transakcji co dane miejsca. Aby zapisac kolejna wizyte bez zmiany statusu, uzyj `PUT /me`.

Opis zapisuje sie dla aktywnej grupy, a pozostale pola miejsca zmieniaja katalog publiczny. Identyfikator pozostaje ten sam (`copied: false`). Zmiana danych dodaje miejsce do listy grupy; zmiana samego statusu nie ujawnia wizyty innym. `400` oznacza niepoprawne pola lub brak grupy, `401` brak lub niepoprawny token, `403` brak czlonkostwa, a `404` brak miejsca.

Oceny `POST /ratings` nadal skladaja sie na wspolna, publiczna srednia i liczbe ocen (`averageRating`, `ratingsCount`); nie sa elementem prywatnej edycji `PATCH`.

Minimalny Retrofit (z adapterem JSON) moze przekazac jawnie zbudowany JSON jako `RequestBody`, co pozwala odroznic pominiete pole od `null`:

```kotlin
data class EditPlaceResponse(
    val id: String,
    val status: String,
    val visibility: String,
    val visitStatus: String? = null,
    val lastVisitedAt: String? = null
)

interface EditPlaceApi {
    @PATCH("api/v1/places/{placeId}")
    suspend fun editPlace(
        @Path("placeId") placeId: String,
        @Header("Authorization") authorization: String,
        @Header("X-Group-Id") groupId: String,
        @Body body: RequestBody
    ): Response<EditPlaceResponse>
}

val json = JSONObject().put("name", name).put("visited", checkboxChecked)
val body = json.toString().toRequestBody("application/json".toMediaType())
val result = editPlaceApi.editPlace(placeId, "Bearer $accessToken", groupId, body)
```

Wymagane sa importy Retrofit (`PATCH`, `Path`, `Header`, `Body`, `Response`), `okhttp3.RequestBody`, `okhttp3.MediaType.Companion.toMediaType`, `okhttp3.RequestBody.Companion.toRequestBody` oraz `org.json.JSONObject`. Aby wyczyscic pole tekstowe, wpisz w `JSONObject` `JSONObject.NULL`, nie pomijaj klucza. Dodatkowe zdjecia nadal przesyla sie osobnymi zadaniami po zapisaniu formularza; nie sa czescia transakcji edycji.

### Przesylanie zdjec z Androida

`POST /api/v1/places/{id}/images` przyjmuje `multipart/form-data` z naglowkami `Authorization: Bearer <accessToken>` i `X-Group-Id: <groupId>`:

- `image` — jeden plik JPEG, PNG lub WebP, maksymalnie 10 MiB (10 485 760 bajtow); serwer sprawdza jego zawartosc.
- `caption` — opcjonalny tekst, maksymalnie 255 znakow.

Android moze przekazac `Uri` zdjecia z aparatu lub galerii przez `ContentResolver`; nie trzeba wyznaczac fizycznej sciezki. Przykladowy Retrofit z OkHttp/Okio:

```kotlin
interface ImageApi {
    @Multipart
    @POST("api/v1/places/{placeId}/images")
    suspend fun uploadImage(
        @Path("placeId") placeId: String,
        @Header("Authorization") authorization: String,
        @Header("X-Group-Id") groupId: String,
        @Part image: MultipartBody.Part,
        @Part("caption") caption: RequestBody?
    ): Response<UploadImageResponse>
}

data class UploadImageResponse(val id: String, val imageUrl: String)

// uri to wynik aparatu lub wyboru z galerii; nie uruchamiaj kodu sieciowego na watku UI.
val body = object : RequestBody() {
    override fun contentType() =
        (contentResolver.getType(uri) ?: "application/octet-stream").toMediaType()

    override fun writeTo(sink: BufferedSink) {
        val stream = contentResolver.openInputStream(uri)
            ?: throw IOException("Nie mozna otworzyc zdjecia")
        stream.source().use { sink.writeAll(it) }
    }
}
val image = MultipartBody.Part.createFormData("image", "photo", body)
val caption = "Widok zamku".toRequestBody("text/plain".toMediaType())
val response = imageApi.uploadImage(placeId, "Bearer $accessToken", groupId, image, caption)
```

Wymagane importy obejmuja `retrofit2.Response`, adnotacje Retrofit, `okhttp3.MultipartBody`, `okhttp3.RequestBody`, `okhttp3.MediaType.Companion.toMediaType`, `okhttp3.RequestBody.Companion.toRequestBody`, `okio.BufferedSink`, `okio.source` i `java.io.IOException`. Biblioteka sama ustawia boundary; nie ustawiaj recznie naglowka `Content-Type` calego zadania.

Odpowiedz `201 Created` zawiera `{"id":"...","imageUrl":"/zwiedzak/api/v1/images/..."}`. `imageUrl` jest sciezka wzgledem domeny (prefiks `/zwiedzak` zalezy od wdrozenia); polacz ja z adresem poczatkowym domeny. Szczegoly zwracaja zdjecia aktywnej grupy. Pobranie obrazu wymaga tokenu i `X-Group-Id`; inne grupy otrzymuja `404`, a niezalogowani `401`. Wczesniej dodane zewnetrzne adresy HTTPS nadal sa udostepniane przez zewnetrzne serwery: API nie moze zapewnic ich prywatnosci.

Szczegoly miejsca zwracaja przy kazdym zdjeciu `id` oraz `canDelete`. `DELETE /api/v1/images/{id}` wymaga tokenu i `X-Group-Id`; zdjecie moze usunac jego autor lub wlasciciel aktywnej grupy. Usuniecie jest natychmiastowe i dotyczy calej grupy. Odpowiedz `204` potwierdza usuniecie; `403` oznacza brak uprawnien, a `404` brak zdjecia w aktywnej grupie. Jesli po usunieciu rekordu nie mozna usunac lokalnego pliku, API zwraca `500` z `IMAGE_CLEANUP_FAILED` i `imageDeleted: true`, a szczegoly trafiaja do logow serwera.

Listy `nearby`, `search` i `me/places` zwracaja `thumbnailUrl` ostatniego zdjecia grupy albo `null`. Jest to adres oryginalnego zdjecia, nie osobny pomniejszony plik: aplikacja musi pobrac go z tokenem i identyfikatorem grupy. Nie uzywaj wspolnego cache prywatnych zdjec. `markerColor` ma wartosc `green`, `gray` lub `red` odpowiednio dla `visited`, `planned`/braku statusu lub `avoid`.

Bledy: `400 INVALID_REQUEST` — brak pliku, nieobslugiwany format lub niepoprawny podpis; `413 IMAGE_TOO_LARGE` — przekroczony limit; `401` — brak lub niepoprawny token; `404 PLACE_NOT_FOUND` — brak dostepu do miejsca; `500` — blad zapisu lub konfiguracji serwera. Przy bardzo duzym zadaniu serwer WWW moze odrzucic je wczesniej wlasna odpowiedzia `413`. Klient powinien obsluzyc takze bledy sieciowe. Nowe zewnetrzne adresy HTTPS nie sa przyjmowane.

Zdjecia sa zapisywane bez kompresji i bez usuwania metadanych (moga zawierac np. lokalizacje EXIF). Nowe pliki znajduja sie w `storage/images/<id_uzytkownika>/<id_zdjecia>`, poza `public_html`; PHP musi miec prawo tworzyc katalogi i zapisywac pliki. Starsze pliki w `storage/images/<id_zdjecia>` pozostaja odczytywalne, bez ich przenoszenia. Katalogu `storage/` nie nalezy nadpisywac ani usuwac podczas aktualizacji. Kopiuj go regularnie razem z baza. Dla Dockera dane zdjec sa w trwalym wolumenie `image_data`.

Na cPanelu wgraj nowy `php/src/Api.php` oraz ukryty `public/.user.ini` do `public_html/zwiedzak/.user.ini`. Ustaw w konfiguracji PHP `upload_max_filesize=10M`, `post_max_size=12M` i `display_errors=Off` (np. przez MultiPHP INI Editor); `.user.ini` dziala tylko, jesli hosting go obsluguje, a zmiany moga wymagac czasu. Bledy PHP sprawdzaj w logach serwera. Zweryfikuj tez limity serwera WWW i dostepne miejsce.

**Wdrozenie zmiany modelu:** wykonaj kopie bazy i `storage/`. Wylacz dostep do API na czas wdrozenia, zastosuj zalegle migracje kategorii i wizyt oraz `database/migrations/20261123_personal_place_data.sql`, a nastepnie `database/migrations/20261126_groups.sql`. Wgraj API i nowa aplikacje Android. Migracja z 23 listopada publikuje wszystkie istniejace miejsca, takze prywatne, oczekujace, odrzucone i dawne kopie; nie scala duplikatow. Przejrzyj dane przed migracja. Migracja grup utrwala liste dawnych osobistych miejsc i zdjec, ale nie kopiuje ich do zaproszonych grup ani nie usuwa. Szczegoly przenoszenia znajduja sie w sekcji „Grupy i prywatnosc”. Stare aplikacje nie obsluguja `X-Group-Id` i nie moga zapisywac grupowych danych. API nie moze cofnac wczesniejszego dostepu do zewnetrznych adresow ani zdjec juz pobranych przez inne osoby.

Przy tworzeniu publicznego miejsca API porownuje znormalizowana nazwe i pobliskie miejsca w promieniu 100 m; zwraca `409 POSSIBLE_DUPLICATES` albo `409 NEARBY_PLACES_REQUIRE_CONFIRMATION`. Klient moze ponowic dodawanie z `confirmDistinct: true`, jesli to odrebne miejsce.

Wyszukiwanie obsluguje parametry `name` i `address` (fragment tekstu, bez rozrozniania wielkosci liter), `visited=true|false` oraz `limit` (1–100, domyslnie 50). Mozna laczyc filtry. `visited=true` obejmuje statusy `visited` i `avoid`; `visited=false` obejmuje miejsca bez statusu wizyty i `planned`. Filtr wizyty wymaga tokenu Bearer, bo status jest prywatny dla danego uzytkownika. Przyklady dla instalacji w `/zwiedzak`:

```text
GET https://miejsca.webd.pro/zwiedzak/api/v1/places/search?name=ci
GET https://miejsca.webd.pro/zwiedzak/api/v1/places/search?address=Warszawa
GET https://miejsca.webd.pro/zwiedzak/api/v1/places/search?name=zamek&visited=false

# Przycisk "Tylko moje" w Androidzie (wymaga tokenu), działa też w /places/nearby i /places/search:
GET https://miejsca.webd.pro/zwiedzak/api/v1/places/nearby?lat=52.23&lng=21.01&mine=true
GET https://miejsca.webd.pro/zwiedzak/api/v1/places/search?mine=true&visited=false
```

W zapytaniu z `visited` dodaj naglowek `Authorization: Bearer TWOJ_TOKEN`. Wyszukiwanie adresu zwraca tylko obiekty, ktore maja zapisany adres.

## Import otwartych danych z Polski

`data/wikidata-polish-castles.json` zawiera 535 zamkow w Polsce z nazwami i wspolrzednymi pobranymi z Wikidata; 294 rekordy maja krotki opis z Wikidata. Dane Wikidata sa udostepniane na licencji CC0 1.0. W bazie kazdy rekord zachowuje identyfikator i link do zrodla, licencje oraz `locationPrecision: approximate`. API zwraca te pola w szczegolach i liscie pobliskich miejsc. Dane sa publiczne i widoczne dla wszystkich, a status uzytkownika (planowane/odwiedzone/unikane) pozostaje prywatny.

Wszystkie ponizsze importy wymagaja dokladnie jednego administratora w tabeli `users`. Nowe obiekty otrzymuja go jako wlasciciela; import nie tworzy osobnego konta technicznego i nie zmienia wlasciciela istniejacych rekordow. Brak lub wiecej niz jeden administrator powoduje blad. Nie uruchamiaj starszych kopii tych skryptow: tworzyly konto techniczne i mogly zmienic adres istniejacego administratora po dodaniu ograniczenia jednego administratora.

### Import dworow przez phpMyAdmin

`data/wikidata-polish-manors.json` zawiera 2794 obiekty w Polsce sklasyfikowane w Wikidata jako polskie dwory (klasa `Q16974307`) lub jej podklasy; 387 rekordow ma polski opis. Aby je dodac, w phpMyAdmin wybierz baze Zwiedzaka, otworz **Import**, wybierz `database/import-wikidata-manors.sql` i uruchom import. Nie trzeba ponownie importowac schematu ani zamkow. Skrypt jest powtarzalny, zapisuje obiekty jako publiczne w kategorii `dwor`, zachowuje QID/licencje Wikidata i pomija bliskie duplikaty o tej samej znormalizowanej nazwie.

Klasyfikacje i nazwy pochodza z Wikidata (CC0 1.0), wiec moga zawierac nieprecyzyjne lub blednie sklasyfikowane wpisy; wspolrzedne oznaczone sa jako przyblizone. Sprawdz rekordy po imporcie przed poleganiem na nich.

### Import czeskich zamkow i zabytkow przez phpMyAdmin

Jesli potrzebne sa tylko zamki, uzyj `database/import-wikidata-czech-castles.sql`.
Zawiera 2344 rekordy sklasyfikowane jako `zamek` z ponizszej migawki, w tym
czeskie rezydencje typu zamek. Przed importem zrob kopie bazy; w phpMyAdmin
wybierz istniejaca baze i uruchom plik w zakladce **Import**. Wymagany jest
aktualny schemat z polami pochodzenia danych, kategoria `zamek` i dokladnie
jeden administrator. Nie uruchamiaj kilku importow rownoczesnie. Wynik
`inserted_rows` podaje liczbe nowych miejsc. Skrypt nie nadpisuje istniejacych
QID ani miejsc, pomija podobne nazwy w przyblizonym obszarze 100 m, takze wewnatrz
zestawu; takie pominiecie nie zawsze oznacza prawdziwy duplikat. Ponowny import
jest bezpieczny, ale nie aktualizuje wczesniej dodanych miejsc.

`data/wikidata-czech-heritage.json` zawiera 4673 obiekty w Czechach z nazwami, wspolrzednymi i — jesli byly dostepne — czeskimi opisami z Wikidata. Zestaw obejmuje zamki (`zamek`, 2344), dwory (`dwor`, 460), grody/hradiste (`grod`, 336), fortece (`forteca`, 19), stanowiska archeologiczne (`stanowisko_archeologiczne`, 622) i inne miejsca zabytkowe, w tym obiekty z lista UNESCO (`zabytkowe_miejsce`, 892). Rekordy maja link do QID i licencje CC0 1.0.

Aby zaimportowac dane, w phpMyAdmin wybierz baze Zwiedzaka, otworz **Import**, wybierz `database/import-wikidata-czech-heritage.sql` i rozpocznij import. Baza musi juz miec aktualny schemat oraz migracje `20261111` i `20261112`; nie importuj ponownie schematu. Plik mozna uruchamiac ponownie: rekordy sa identyfikowane przez QID, a publiczne wpisy o tej samej znormalizowanej nazwie w odleglosci do 100 m sa pomijane. Dane sa dodawane jako publiczne i zatwierdzone; nie zawieraja zdjec ani statusow odwiedzin.

To migawka Wikidata, a nie kompletna ani urzedowo zweryfikowana ewidencja. Nazwy i klasyfikacje moga byc niepelne lub bledne, a wspolrzedne sa oznaczone jako przyblizone. Do wyodrebnienia Czech uzyto kraju `Q213`, wspolrzednych i filtrow geograficznych; przy braku czeskiej nazwy uzyto angielskiej.

Czeski katalog otwartych danych udostepnia krajowy plik [Kulturni pamatky NPÚ](https://www.pamatkovykatalog.cz/opendata/npu_opendata_KP.csv) na licencji CC BY 4.0 z atrybucja dla Narodniho pamatkoveho ustavu. Plik zawiera adresy i lokalizacje opisowe, ale nie wspolrzedne GPS wymagane przez API, dlatego nie zostal polaczony z tym importem. Strona [hrady-zriceniny.cz](https://www.hrady-zriceniny.cz/) nie zostala uzyta jako zrodlo rekordow, opisow ani zdjec, poniewaz nie znaleziono tam otwartej licencji na ich hurtowe wykorzystanie.

Zrodla uzytego zestawu: [Wikidata](https://www.wikidata.org/) (CC0 1.0), pobrane zapytaniem SPARQL przez [QLever](https://qlever.cs.uni-freiburg.de/api/wikidata).

### Import wloskich zamkow i palacow przez phpMyAdmin

`data/wikidata-italian-castles-palaces.json` zawiera 12 734 obiekty: 4061 zamkow i 8673 palace. Dane pochodza z [Wikidata](https://www.wikidata.org/wiki/Wikidata:Data_access) (CC0), pobrane 2 grudnia 2026 przez [QLever](https://qlever.dev/api/wikidata) i [Wikidata Query Service](https://query.wikidata.org/). Zestaw obejmuje elementy z krajem Wlochy (`Q38`), wspolrzednymi oraz klasa zamku (`Q23413`) lub palacu (`Q16560`) albo ich podklasa. Dodatkowo obejmuje obiekty oznaczone jako zabytki, ktorych wloska nazwa zaczyna sie od `Castel`, `Castello` lub `Palazzo`, aby uwzglednic m.in. zabytki opisane w Wikidata jako muzea. Nazwy sa przede wszystkim wloskie, a dostepne krotkie opisy polskie lub wloskie. Zdjec nie importowano.

Zrob kopie bazy i w phpMyAdmin wybierz baze Zwiedzaka. W zakladce **Import** wskaz `database/import-wikidata-italian-castles-palaces.sql` (ok. 3 MB). Wymagane sa aktualny schemat i migracje pochodzenia danych; nie importuj ponownie schematu. Skrypt tworzy kategorie `palac`, jesli jeszcze nie istnieje. Dodaje publiczne obiekty; nie nadpisuje istniejacych rekordow o tym samym Wikidata QID ani zmian uzytkownikow. Wczesniej istniejace publiczne miejsca o tej samej znormalizowanej nazwie w przyblizonym obszarze 100 m sa pomijane. Takie podobienstwo moze oznaczac zarowno duplikat, jak i dwa pobliskie miejsca; zbiory pomijaja tez podobne wpisy wewnatrz migawki. Ponowny import nie tworzy duplikatow QID. Nie uruchamiaj rownolegle kilku importow.

To niekompletna, automatyczna migawka; szczegolnie wyszukiwanie po nazwie moze obejmowac niewlasciwie sklasyfikowane obiekty lub pominac inne. Klasyfikacje i wspolrzedne nalezy zweryfikowac; polozenie zapisano jako przyblizone. Wymagany `P17` i filtr geograficzny nie gwarantuja pelnego ani idealnie dokladnego wykazu Wloch.

Import lokalny (powtarzalny, bez tworzenia duplikatow):

```powershell
docker compose run --rm --no-deps api-php php -l php/bin/import-wikidata-castles.php
docker compose run --rm --no-deps api-php php php/bin/import-wikidata-castles.php
```

Import zamkow przez phpMyAdmin: wybierz docelowa baze, otworz zakladke **Import**, wskaż plik `database/import-wikidata-castles.sql` i rozpocznij import. Na nowej bazie najpierw zaimportuj `database/schema-hosting.sql`. Jesli tabele juz istnieja ze starszej wersji, najpierw wykonaj brakujace migracje z `database/migrations/` — obie sa potrzebne do aktualnych pol statusu wizyty i pochodzenia danych. Import dodaje publiczne i zatwierdzone rekordy, zachowuje identyfikatory Wikidata/licencje, pomija bliskie duplikaty o tej samej nazwie i mozna go powtarzac.

Zrodlo: [Wikidata](https://www.wikidata.org/) (CC0 1.0), przez [QLever SPARQL](https://qlever.cs.uni-freiburg.de/api/wikidata). Import obejmuje elementy z polskimi nazwami i wspolrzednymi geograficznymi sklasyfikowane jako zamki lub podklasy zamkow. To nie jest kompletna urzedowa ewidencja zabytkow.

Status wizyty jest osobisty i nie zmienia widoku innych uzytkownikow. Endpoint `nearby` zwraca `visitStatus` oraz `markerColor`: `planned`/`gray` (nieodwiedzone), `visited`/`green` (odwiedzone) lub `avoid`/`red` (odwiedzone, bez planu powrotu). Bez logowania `visitStatus` jest `null`, a kolor domyslny `gray`. Zmiane zapisuje sie przez `PUT /api/v1/places/{id}/me` z body JSON, np. `{"status":"avoid"}`.

Jesli lokalna baza lub hosting ma juz utworzone tabele, wykonaj jednorazowo odpowiednie migracje z `database/migrations/` przed importem danych. Dla cPanel importuj pliki migracji i plik importu danych w phpMyAdmin; dla lokalnego Dockera uzyj `docker compose exec -T db mysql -u root -p"<haslo-root>" zwiedzak < database/migrations/<plik>.sql`.

Aby nadac uprawnienia istniejacemu uzytkownikowi, upewnij sie, ze nie ma innego administratora, a nastepnie wykonaj w bazie:

```sql
UPDATE users SET role = 'admin' WHERE email = 'admin@example.com';
```

Sprawdz, czy zapytanie zmienilo jeden wiersz; jesli konto nie istnieje, nalezy je najpierw zarejestrowac. Rola `admin` zachowuje wszystkie uprawnienia zwyklego uzytkownika.

## Zdjecia i lokalizacja

Zdjecia sa przechowywane poza MySQL, a baza zapisuje ich identyfikatory i starsze adresy zewnetrzne. Aplikacja Android pobiera lokalizacje po uzyskaniu zgody systemowej i przesyla wspolrzedne do endpointu `nearby`; API nie przechowuje historii polozenia telefonu.

## Poprzednia wersja Node.js

Pliki TypeScript w `src/` i konfiguracja npm sa pozostawione jako poprzedni lokalny prototyp. Nie sa dolaczane do `zwiedzak-cpanel.zip`; do wdrozenia PHP korzystaj z `public/`, `php/`, `database/schema-hosting.sql` oraz katalogow `data/` i `database/migrations/` dla importu i aktualizacji.
