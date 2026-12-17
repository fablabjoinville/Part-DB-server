# Tela de controle da gaveteira: plano de implementação

> **Para agentes:** SUB-SKILL OBRIGATÓRIA: use superpowers:subagent-driven-development ou superpowers:executing-plans para executar este plano tarefa por tarefa. Os passos usam checkbox (`- [ ]`) para acompanhamento.

**Objetivo:** página **Ferramentas → Gaveteira** (`/{locale}/gaveteira`) para acender gavetas e linhas da gaveteira na mão e comandar o WLED (liga/desliga, brilho, preset, apagar destaque).

**Arquitetura:**
- `WledGeometry` (novo) concentra o cálculo de coordenadas que hoje está privado no `WledHighlightHandler`; handler e tela usam o mesmo código.
- `WledClient` (novo) é o único lugar que fala HTTP com o WLED, de forma síncrona e com timeout curto. Ele também agenda o apagar via `WledRestoreMessage`.
- `DrawerGridBuilder` (novo) monta o modelo da grade (linhas, células, nº de peças) para o Twig.
- `ElectrodrawerController` (novo): uma rota GET da página e rotas POST JSON das ações; a UI é um controller Stimulus.

**Stack:** PHP 8.2+, Symfony 7.4, Doctrine, Twig, Stimulus, Bootstrap 5 (tema `fablab`), PHPUnit. Testes com SQLite (`.env.test`) e transport `async` `in-memory://`. HTTP fake com `Symfony\Component\HttpClient\MockHttpClient`.

**Spec:** `docs/superpowers/specs/2026-12-17-gaveteira-controle-design.md`

## Restrições globais

- Rotas sob o prefixo `{_locale}` automático. Paths: `/gaveteira` (GET), `/gaveteira/acender` (POST), `/gaveteira/apagar` (POST), `/gaveteira/energia` (POST), `/gaveteira/brilho` (POST), `/gaveteira/preset` (POST).
- Acesso: `IS_AUTHENTICATED_FULLY` **e** `@storelocations.read` em todas as rotas. O anônimo do quiosque nunca acessa.
- Toda rota POST exige CSRF com o id `electrodrawer`. Token inválido → 403 JSON `{"ok": false}`.
- Resposta das ações: JSON `{"ok": true}` ou `{"ok": false, "error": "<texto traduzido>"}`. Erro de comunicação com o WLED responde **200** com `ok: false`; entrada inválida responde **400**.
- Segmento do destaque: id **1** (ELECTRODRAWER). Matriz de **60** colunas × **6** linhas.
- Host: `rowConfig[linha].host` > `WledSettings::$wledHost`. Sem host → `ok: false` com `electrodrawer.error.no_host`.
- Timeout HTTP para o WLED: **3 s** nas ações, **2 s** na leitura de presets/estado ao abrir a página.
- Limites aceitos: cor `#RRGGBB`; efeito 0–186; duração 1–255 s; brilho 0–255; preset 1–250.
- Nenhum `<script>` inline: JS em `assets/controllers/pages/electrodrawer_controller.js`.
- Textos com chaves `electrodrawer.*` em `translations/messages.en.xlf` e `messages.pt_BR.xlf`.
- Código novo em arquivos novos. Mudanças em arquivos existentes só em: `WledHighlightHandler`, `WledRestoreHandler`, `WledRestoreMessage`, `ToolsTreeBuilder` e os `.xlf`.

## Foco de revisão

1. **WLED desligado ou fora da rede:** a página precisa abrir em até ~2 s, com a grade e o aviso "WLED fora do ar"; as ações respondem `ok: false` com mensagem, nunca 500. Fica nas Tarefas 2 e 4 (`testStateReturnsNullWhenUnreachable`, `testPageRendersWhenWledOffline`).
2. **Tocar várias gavetas seguidas:** o timer da primeira não pode apagar a segunda antes da hora. O `WledRestoreMessage` passa a carregar um token, e o restore só apaga se o token ainda for o último. Fica na Tarefa 2 (`testRestoreSkipsWhenNewerHighlightExists`).
3. **Célula ou linha inválida no POST** (`Z99`, `E61`, `E0`, `A13`, texto qualquer): deve dar 400 sem chamar o WLED. Fica nas Tarefas 1 e 4 (`testCellOutOfRange`, `testLightRejectsInvalidTarget`).
4. **`rowConfig` com JSON inválido ou vazio:** a página mostra "Mapa de linhas inválido" em vez de 500, e o handler atual continua só registrando warning. Fica nas Tarefas 1 e 3 (`testInvalidRowConfigGivesNoRows`, `testBuildWithInvalidRowConfig`).
5. **Cor/efeito/duração fora do limite** (`#GGG`, `-1`, `999`): 400. Fica na Tarefa 4 (`testLightRejectsInvalidOptions`).

---

### Task 1: `WledGeometry` (coordenadas das gavetas e linhas)

**Arquivos:**
- Criar `src/Services/Wled/WledGeometry.php` e `src/Services/Wled/WledArea.php`
- Modificar `src/MessageHandler/WledHighlightHandler.php` (usar `WledGeometry`, apagar `resolveSegmentCoords`)
- Teste: `tests/Services/Wled/WledGeometryTest.php`

**Interfaces:**
- Produz `final readonly class WledArea { public function __construct(public int $startX, public int $stopX, public int $startY, public int $stopY, public ?string $host) }` (`stop*` exclusivos, `host` = override da linha ou `null`).
- Produz `final class WledGeometry` com `public const MATRIX_WIDTH = 60;` e:
  - `public function rows(): array` → `array<string, array{y:int, perDrawer:int, drawers:int, host:?string}>` ordenado por `y` crescente; `drawers = intdiv(60, perDrawer)`. JSON inválido ou vazio → `[]`.
  - `public function cell(string $name): ?WledArea` → nome `^([A-Za-z]+)(\d+)$`, letra existente, 1 ≤ número ≤ `drawers`; senão `null`.
  - `public function row(string $letter): ?WledArea` → linha inteira (`startX 0`, `stopX drawers*perDrawer`).
  - `public function forLocation(StorageLocation $l): ?WledArea` → override manual (`wled_led_start/end`, y 0–1, host `null`) primeiro, depois `cell($l->getName())`.
- Construtor: `__construct(WledSettings $settings)`.

- [ ] **Passo 1: testes que falham.** Com o `rowConfig` padrão:
  - `testRowsOrderedByY`: chaves `['F','E','D','C','B','A']`; `rows()['A']['drawers'] === 12`, `['B']['drawers'] === 30`, `['F']['drawers'] === 60`.
  - `testCell`: `cell('E35')` == `WledArea(34, 35, 1, 2, null)`; `cell('a3')` == `WledArea(10, 15, 5, 6, null)`; `cell('B30')` == `WledArea(58, 60, 4, 5, null)`.
  - `testCellOutOfRange`: `null` para `'Z9'`, `'E0'`, `'E61'`, `'A13'`, `'B31'`, `'E 35'`, `''`.
  - `testRow`: `row('A')` == `WledArea(0, 60, 5, 6, null)`; `row('z')` é `null`.
  - `testRowHostOverride`: rowConfig `{"G":{"y":0,"perDrawer":1,"host":"10.0.0.9"}}` → `cell('G1')->host === '10.0.0.9'`.
  - `testInvalidRowConfigGivesNoRows`: `'{'` e `''` → `rows() === []`, `cell('E1') === null`.
  - `testForLocationManualOverrideWins`: local `E35` com start 3/end 5 → `WledArea(3, 6, 0, 1, null)`.
- [ ] **Passo 2:** `php bin/phpunit tests/Services/Wled/WledGeometryTest.php` → FAIL (classe não existe).
- [ ] **Passo 3:** implementar `WledArea` e `WledGeometry`. Trocar no handler a chamada a `resolveSegmentCoords` por `forLocation()`, mantendo o `logger->warning` quando vier `null`.
- [ ] **Passo 4:** rodar `tests/Services/Wled/` inteiro → PASS.
- [ ] **Passo 5:** commit `refactor(wled): extrair cálculo de coordenadas para WledGeometry`.

### Task 2: `WledClient` e restore com token

**Arquivos:**
- Criar `src/Services/Wled/WledClient.php`
- Modificar `src/Message/WledRestoreMessage.php` (novo `public readonly ?string $token = null`), `src/MessageHandler/WledRestoreHandler.php` e `src/MessageHandler/WledHighlightHandler.php` (passar a usar `WledClient::highlight()`)
- Teste: `tests/Services/Wled/WledClientTest.php`

**Interfaces:**
- Consome `WledArea`, `WledSettings`.
- Produz `class WledClient` (não `final`, para a Task 4 trocar por um fake no container), com construtor `(HttpClientInterface $http, MessageBusInterface $bus, CacheItemPoolInterface $cache, WledSettings $settings, LoggerInterface $logger)` e:
  - `public function resolveHost(WledArea $a): ?string`
  - `public function highlight(WledArea $a, string $color, int $effect, int $durationS): bool`: faz POST do segmento 1 com o payload atual do handler (`sx 60`, `bri 255`, `on true`), grava `wled.highlight_token.<host>` = token aleatório no cache e despacha `WledRestoreMessage($host, $token)` com `DelayStamp($durationS*1000)`. Devolve `false` se não houver host, se der erro HTTP ou se vier `success` diferente de `true`.
  - `public function clearHighlight(?string $host = null): bool`: `{"seg":[{"id":1,"on":false}]}` e apaga o token do cache.
  - `public function setPower(bool $on): bool`, `setBrightness(int $bri): bool`, `applyPreset(int $id): bool`: POST `{"on":…}`, `{"bri":…}`, `{"ps":…}`.
  - `public function state(): ?array`: GET `/json/state` com timeout 2 s, devolve `['on'=>bool,'bri'=>int,'ps'=>int]`, ou `null` se falhar.
  - `public function presets(): array`: GET `/presets.json` com timeout 2 s, devolve `array<int,string>` (id → nome; ignora o `0` e os sem nome), ou `[]` se falhar.
  - Os métodos sem `WledArea` usam `WledSettings::$wledHost`; ações com timeout 3 s.
- `WledRestoreHandler::__invoke`: se `$token !== null` e o token no cache for outro, não faz nada. Sem token (mensagens antigas na fila), apaga como hoje. Injeta `CacheItemPoolInterface`.

- [ ] **Passo 1: testes que falham** (MockHttpClient com callback que grava método, URL e corpo; bus fake como em `WledHighlightDispatcherTest`; `ArrayAdapter` como cache):
  - `testHighlightPostsSegmentAndSchedulesRestore`: `highlight(cell E35, '#00FF00', 1, 30)` → POST `http://192.168.1.33/json/state` com `seg[0]` `{id:1,start:34,stop:35,startY:1,stopY:2,col:[[0,255,0],[0,0,0]],fx:1}`; 1 mensagem no bus, com `DelayStamp` de 30000 e token igual ao do cache.
  - `testHighlightFalseWithoutHost`: `wledHost=''` → `false`, 0 requisições.
  - `testHighlightFalseWhenUnreachable`: MockResponse com `error` de transporte → `false`, nada no bus.
  - `testRestoreSkipsWhenNewerHighlightExists`: dois `highlight()` seguidos; rodar o `WledRestoreHandler` com a primeira mensagem → 0 POST; com a segunda → 1 POST `{"seg":[{"id":1,"on":false}]}`.
  - `testRestoreWithoutTokenStillClears`: `new WledRestoreMessage('h')` → 1 POST.
  - `testPresetsParsesNames`: corpo `{"0":{},"1":{"n":"Scrolling Text"},"2":{"n":"Waving"}}` → `[1=>'Scrolling Text', 2=>'Waving']`.
  - `testStateReturnsNullWhenUnreachable`: erro de transporte → `state() === null` e `presets() === []`.
- [ ] **Passo 2:** rodar `tests/Services/Wled/WledClientTest.php` → FAIL.
- [ ] **Passo 3:** implementar o `WledClient`, ajustar a mensagem e os dois handlers. O `WledHighlightHandler` vira: `forLocation()` → `highlight($area, settings.color, settings.effect, settings.duration)`.
- [ ] **Passo 4:** rodar `tests/Services/Wled/` e `tests/Controller/KioskControllerTest.php` → PASS.
- [ ] **Passo 5:** commit `feat(wled): WledClient e restore que respeita destaque mais novo`.

### Task 3: `DrawerGridBuilder` (modelo da grade)

**Arquivos:**
- Criar `src/Services/Wled/DrawerGridBuilder.php`
- Teste: `tests/Services/Wled/DrawerGridBuilderTest.php` (KernelTestCase, banco de teste)

**Interfaces:**
- Consome `WledGeometry::rows()`.
- Produz `final class DrawerGridBuilder { public function build(): array }` → lista de linhas `array{letter:string, perDrawer:int, cells: list<array{name:string, locationId:?int, parts:int}>}` na ordem de `rows()`. O `name` é `letter` + número com 2 dígitos (`E01`, `A12`), que é o padrão das gavetas no lab.
- A contagem é uma DQL única: `SELECT s.id, s.name, COUNT(DISTINCT IDENTITY(pl.part)) FROM StorageLocation s LEFT JOIN PartLot pl WITH pl.storage_location = s GROUP BY s.id`. A comparação de nome é case-insensitive e aceita com ou sem zero à esquerda (`E5` e `E05` caem na mesma célula).

- [ ] **Passo 1: testes que falham:**
  - `testBuildCountsPartsPerDrawer`: cria o local `E05` com 2 peças (3 lotes, sendo 2 da mesma peça) → célula `E05` com `parts === 2` e `locationId` definido; célula `E06` com `parts === 0` e `locationId === null`.
  - `testBuildShapes`: 6 linhas, primeira `F` com 60 células, última `A` com 12, última célula de `B` é `B30`.
  - `testBuildWithInvalidRowConfig`: `rowConfig='{'` → `[]`.
- [ ] **Passo 2:** rodar o teste → FAIL.
- [ ] **Passo 3:** implementar.
- [ ] **Passo 4:** rodar o teste → PASS.
- [ ] **Passo 5:** commit `feat(gaveteira): modelo da grade com contagem de peças`.

### Task 4: página, ações, menu e traduções

**Arquivos:**
- Criar `src/Controller/ElectrodrawerController.php`, `templates/tools/electrodrawer/electrodrawer.html.twig`, `assets/controllers/pages/electrodrawer_controller.js`
- Modificar `src/Services/Trees/ToolsTreeBuilder.php` (item em `getToolsNode()`, ícone `fa-lightbulb`, condição `@storelocations.read`) e `translations/messages.{en,pt_BR}.xlf`
- Teste: `tests/Controller/ElectrodrawerControllerTest.php`

**Interfaces:**
- Consome `WledGeometry::cell()/row()`, `WledClient` (todos os métodos públicos) e `DrawerGridBuilder::build()`.
- Rotas: `electrodrawer_index` GET `/gaveteira`; `electrodrawer_light` POST `/gaveteira/acender` com campos `target` (célula `E35` ou letra `E`), `color`, `effect` e `duration`; `electrodrawer_clear` POST `/gaveteira/apagar`; `electrodrawer_power` POST `/gaveteira/energia` (`on` = `1|0`); `electrodrawer_brightness` POST `/gaveteira/brilho` (`bri`); `electrodrawer_preset` POST `/gaveteira/preset` (`id`). Todas recebem `_token`.
- O Twig recebe `grid`, `state` (`?array`), `presets`, `defaults` (`color`, `effect`, `duration` vindos de `WledSettings`) e `rowConfigInvalid` (bool).
- Stimulus: cada célula ou rótulo de linha é um `<button data-action="pages--electrodrawer#light" data-target-name="E35">`. Célula sem local cadastrado recebe `opacity-50`; célula com peças mostra o número pequeno. Toque válido marca a célula ativa por `duration` s. Resposta `ok:false` mostra o `error` num `alert` Bootstrap no topo. Botões com no mínimo 44 px e grade com `overflow-x: auto`.

- [ ] **Passo 1: testes que falham** (WebTestCase; login como `admin` da fixture; `static::getContainer()->set(WledClient::class, $fake)`, com um fake que estende `WledClient`, grava as chamadas e devolve valores configuráveis):
  - `testAnonymousIsDenied`: GET `/pt_BR/gaveteira` sem login → redirect para o login (302).
  - `testPageRendersGrid`: 200; 6 linhas; existe o botão `[data-target-name="A12"]` e não existe `A13`; o select de preset tem "Scrolling Text".
  - `testPageRendersWhenWledOffline`: fake com `state()` `null` e `presets()` `[]` → 200 e texto `electrodrawer.offline` traduzido.
  - `testLightCell`: POST `target=E35&color=#00FF00&effect=1&duration=30` com token válido → `{"ok":true}` e o fake recebeu `highlight(WledArea(34,35,1,2,null), '#00FF00', 1, 30)`.
  - `testLightRow`: `target=A` → `highlight` com `WledArea(0,60,5,6,null)`.
  - `testLightRejectsInvalidTarget`: para `Z99`, `E61`, `A13`, `xx` → 400 e nenhuma chamada ao fake.
  - `testLightRejectsInvalidOptions`: `color=#GGG`, `effect=-1`, `effect=187`, `duration=0`, `duration=256` → 400.
  - `testLightWledFailure`: fake `highlight` devolve `false` → 200 `{"ok":false,"error":…}`.
  - `testBadCsrfIs403`: token errado em `/gaveteira/apagar` → 403 e nenhuma chamada.
  - `testPowerBrightnessPresetClear`: cada rota chama o método certo com o valor convertido (`on=0` → `setPower(false)`, `bri=300` → 400, `id=2` → `applyPreset(2)`).
- [ ] **Passo 2:** rodar o teste → FAIL.
- [ ] **Passo 3:** implementar o controller, o template (estendendo `main_card.html.twig`, como `tools/reel_calculator`), o controller Stimulus, o item de menu e as traduções. Chaves mínimas: `electrodrawer.title`, `.power`, `.brightness`, `.preset`, `.clear`, `.color`, `.effect`, `.duration`, `.offline`, `.row_config_invalid`, `.error.wled`, `.error.no_host`, `.error.invalid`. Em pt_BR, o título é "Gaveteira".
- [ ] **Passo 4:** rodar `tests/Controller/ElectrodrawerControllerTest.php`, `tests/Services/Wled/` e `tests/Controller/SidebarVisibilityTest.php` → PASS. Rodar `yarn build` (ou o build do devenv) sem erro.
- [ ] **Passo 5:** teste manual no devenv local (`.superpowers/devenv/dev`, admin/test), com `wledHost=192.168.1.33`: acender `E35`, a linha `A`, trocar o preset e apagar, olhando a gaveteira de verdade.
- [ ] **Passo 6:** atualizar `docs/usage/electrodrawer.md`: seção "Tela Gaveteira"; corrigir a descrição do segmento 0 ("FABLAB", texto rolando, e não preto congelado) e o host padrão (vazio; o lab usa 192.168.1.33).
- [ ] **Passo 7:** commit `feat(gaveteira): tela de controle dos LEDs`.

### Depois do plano (fora das tarefas)

PR `gaveteira-controle` → `master` no fork. Merge só quando o usuário pedir. O deploy no CT 100 segue o roteiro dos PRs anteriores (backup em `/root/backups/`, tag `partdb-fablab:pre-gaveteira`) e depende do Proxmox 192.168.1.15 estar acessível.
