# Quiosque touch: plano de implementação

> **Para agentes:** SUB-SKILL OBRIGATÓRIA: use superpowers:subagent-driven-development ou superpowers:executing-plans para executar este plano tarefa por tarefa. Os passos usam checkbox (`- [ ]`) para acompanhamento.

**Objetivo:** criar telas `/quiosque` no fork do Part-DB para uma tela touch sem login. A pessoa busca o componente, vê a gaveta acender e registra a retirada.

**Arquitetura:**
- Um controller Symfony próprio (`KioskController`) com templates Twig em `templates/kiosk/`. Eles usam um layout próprio, sem navbar nem barra lateral.
- A lógica fica em três serviços pequenos: um parser de valores, uma busca do quiosque e um dispatcher do WLED extraído do `PartController`.
- A retirada reaproveita o `PartLotWithdrawAddHelper`.
- O JavaScript fica todo em controllers Stimulus, por causa da CSP.

**Stack:** PHP 8.2+, Symfony 7.4, Doctrine, Twig, Stimulus, Bootstrap 5 com o tema `fablab`, Webpack Encore e PHPUnit. Nos testes, o banco é SQLite (`.env.test`) e o transport `async` do Messenger é `in-memory://`.

**Spec:** `docs/superpowers/specs/2026-12-15-quiosque-touch-design.md`

## Restrições globais

- Rotas sob o prefixo `{_locale}` automático (`config/routes/attributes.yaml`). Paths: `/quiosque`, `/quiosque/categoria/{id}`, `/quiosque/busca`, `/quiosque/peca/{id}`, `/quiosque/peca/{id}/retirar` (POST) e `/quiosque/peca/{id}/acender/{lotId}` (POST).
- O quiosque funciona sem login, como usuário anônimo (`User::ID_ANONYMOUS = 1`). Cada ação confere a permissão com `denyAccessUnlessGranted`. Nenhuma rota do quiosque edita cadastro.
- Comentário da retirada: exatamente `Retirada no quiosque`.
- Inatividade: volta ao início depois de **60 s**.
- Alvos de toque com no mínimo **56 px**. O layout funciona de **1024×768** até **1920×1080** na horizontal.
- Campos de busca com `inputmode="none"`. O teclado da página tem letras, números, `,` e as teclas `p` `n` `µ` `k` `M` `Ω` `F`.
- A busca por valor considera só parâmetros com unidade `Ω`, `F` ou `H`. A tolerância relativa é `1e-6`.
- Nenhum `<script>` inline: o JS fica em `assets/controllers/kiosk/*_controller.js`.
- Todos os textos da UI usam chaves `kiosk.*` em `translations/messages.en.xlf` e `messages.pt_BR.xlf`.
- Código novo em arquivos novos. Mudanças em arquivos do upstream ficam no mínimo: `PartController` (usar o dispatcher), `webpack.config.mjs` (entrada `kiosk`) e os `.xlf`.

## Foco de revisão

Casos que nenhum teste das tarefas cobre e que mais podem atrapalhar quem usa o quiosque:

1. **Toque duplo em PEGUEI:** deve retirar uma vez só. Fica na Tarefa 5: botão desabilitado no submit, POST seguido de redirect e teste de que o segundo POST com o mesmo token CSRF é recusado.
2. **Busca vazia, só com espaços ou com 500 caracteres:** deve devolver 200 com "nenhum resultado", sem erro 500. Fica na Tarefa 3, com o teste `testSearchHandlesEmptyAndHugeInput`.
3. **WLED desligado ou fora da rede:** a página da peça deve abrir na hora. O destaque é só uma mensagem assíncrona e nunca uma chamada HTTP na requisição. Fica na Tarefa 2, com o teste de que `dispatchForPart` só enfileira no transport `async`.
4. **Peça sem imagem, sem local ou sem lote:** o cartão e a página devem aparecer com placeholder e com "Estoque ainda não contado", sem erro de Twig. Fica na Tarefa 4, com o teste `testPartPageWithoutImageOrLots`.
5. **Retirada maior que o lote, quantidade 0 ou negativa, ou lote de outra peça:** a retirada deve ser recusada com mensagem, sem mudar o estoque. Fica na Tarefa 5, com o teste `testWithdrawRejectsInvalidAmounts`.

---

### Tarefa 1: parser de valores elétricos

**Arquivos:**
- Criar `src/Services/Kiosk/ElectricalValueParser.php` e `src/Services/Kiosk/ParsedValue.php`
- Teste: `tests/Services/Kiosk/ElectricalValueParserTest.php`

**Interfaces:**
- Produz `final readonly class ParsedValue { public function __construct(public float $value, public ?string $unit) }`. `$unit` vale `'Ω'`, `'F'`, `'H'` ou `null`.
- Produz `final class ElectricalValueParser { public function parse(string $input): ?ParsedValue }`. Devolve `null` quando a entrada não é um valor.

- [ ] **Passo 1: escrever o teste que falha.** Use um data provider `testParse(string $in, ?float $value, ?string $unit)` com estes casos:
  `'4k7'→4700,null`; `'4,7k'→4700,null`; `'4.7k'→4700,null`; `'4700'→4700,null`; `'4,7 kΩ'→4700,'Ω'`; `'4k7 ohm'→4700,'Ω'`; `'5M6'→5.6e6,null`; `'150M'→150e6,null`; `'100n'→1e-7,null`; `'4n7'→4.7e-9,null`; `'10µ'→1e-5,null`; `'10u'→1e-5,null`; `'22pF'→2.2e-11,'F'`; `'10 Ω'→10,'Ω'`; `'1m'→1e-3,null`.
  Os casos que devem dar `null` são: `'resistor'`, `''`, `'   '`, `'k'`, `'4k7k'` e `'abc4k7'`.
  Compare com `assertEqualsWithDelta($value, $r->value, abs($value) * 1e-9)`.
- [ ] **Passo 2:** rodar `php bin/phpunit tests/Services/Kiosk/ElectricalValueParserTest.php`. Esperado: FAIL, porque a classe ainda não existe.
- [ ] **Passo 3:** implementar `parse()`. Faça trim, troque `,` por `.` e case sem diferenciar maiúsculas na unidade, mas diferenciando nos prefixos: `m` é mili e `M` é mega.
  Regex: `^(\d+(?:\.\d+)?)\s*([pnuµmkKMG])?(\d+)?\s*(Ω|ohms?|F|H)?$`.
  A forma de bancada `4k7` usa o prefixo como vírgula decimal: o terceiro grupo vira os decimais. `K` maiúsculo é aceito como `k`.
- [ ] **Passo 4:** rodar o teste de novo. Esperado: PASS.
- [ ] **Passo 5:** commit `feat(quiosque): parser de valores elétricos (4k7, 100n, 22pF)`.

### Tarefa 2: dispatcher do WLED fora do PartController

**Arquivos:**
- Criar `src/Services/Wled/WledHighlightDispatcher.php`
- Modificar `src/Controller/PartController.php`: os métodos `show`, `highlight` e `highlightLot` passam a usar o serviço, e saem os privados `dispatchWledHighlight` e `isWledHighlightable`.
- Teste: `tests/Services/Wled/WledHighlightDispatcherTest.php`

**Interfaces:**
- Produz `WledHighlightDispatcher::dispatchForPart(Part $part): int`, que devolve quantas mensagens enviou. Produz também `dispatchForLot(PartLot $lot): int`, que devolve 0 ou 1, e `isHighlightable(StorageLocation $location): bool`.
- A regra de `isHighlightable` é a mesma de hoje: `getWledLedStart() !== null` ou nome que casa com `/^[A-Za-z]+\d+$/`.

- [ ] **Passo 1: escrever o teste que falha.** É um teste unitário com um `MessageBusInterface` falso que guarda as mensagens. Monte uma `Part` com três lotes, nos locais `E35`, `Prateleira` e sem local. Afirme:
  - `dispatchForPart` devolve `1`;
  - a mensagem é `WledHighlightMessage` com o `partId` e o `locationId` de `E35`;
  - `isHighlightable` de `Prateleira` com `setWledLedStart(3)` dá `true`;
  - `dispatchForLot` de um lote sem local dá `0`.
- [ ] **Passo 2:** rodar o teste. Esperado: FAIL.
- [ ] **Passo 3:** implementar o serviço e trocar as chamadas no `PartController`, sem mudar respostas nem rotas.
- [ ] **Passo 4:** rodar `php bin/phpunit tests/Services/Wled tests/Controller`. Esperado: PASS, incluindo os testes existentes do `PartController`.
- [ ] **Passo 5:** commit `refactor(wled): extrai WledHighlightDispatcher do PartController`.

### Tarefa 3: busca do quiosque

**Arquivos:**
- Criar `src/Services/Kiosk/KioskPartFinder.php`
- Teste: `tests/Services/Kiosk/KioskPartFinderTest.php`. É um KernelTestCase no banco de teste: crie os dados no teste e faça rollback no `tearDown`.

**Interfaces:**
- Consome `ElectricalValueParser::parse()` da Tarefa 1.
- Produz `KioskPartFinder::topCategories(): list<array{category: Category, count: int}>`. Lista só as categorias raiz com `count > 0`, onde `count` soma as subcategorias (use `CategoryRepository::getPartsCountRecursive`). A ordem é por nome.
- Produz `KioskPartFinder::partsInCategory(Category $c): list<Part>`. Traz a categoria e todas as descendentes (`getFlatList($c)`) e ordena pelo valor do parâmetro em Ω/F/H quando existe; senão, pelo nome.
- Produz `KioskPartFinder::search(string $q, int $limit = 50): list<Part>`. É a união de:
  - texto com `LIKE` em nome, descrição e tags, sem diferenciar maiúsculas;
  - quando `parse($q)` não é `null`, peças com parâmetro de unidade em `['Ω','F','H']` (ou só a unidade digitada) e `abs(value_typical - v) <= abs(v) * 1e-6`.
  O resultado não tem duplicatas e é ordenado como acima.

- [ ] **Passo 1: escrever os testes que falham.** Use 3 resistores com o parâmetro `Resistência` em Ω (4700, 47000, 10) e `Tolerância` 5 em `%`, numa categoria `Resistores` filha de `Passivos`.
  - `testSearchByBenchValue`: `search('4k7')` traz só o de 4700.
  - `testSearchIgnoresPercentParams`: `search('5')` não traz os resistores.
  - `testSearchByText`: `search('resistor')` traz os três.
  - `testTopCategoriesRecursive`: `Passivos` aparece com `count` 3.
  - `testSearchHandlesEmptyAndHugeInput`: `search('')`, `search('   ')` e `search(str_repeat('x', 500))` devolvem `[]` sem exceção.
- [ ] **Passo 2:** rodar o teste. Esperado: FAIL.
- [ ] **Passo 3:** implementar com QueryBuilder de Doctrine, sem SQL nativo, para funcionar em SQLite e MySQL. Filtre o valor em PHP sobre os candidatos de unidade elétrica se o `abs()` não for portátil.
- [ ] **Passo 4:** rodar o teste. Esperado: PASS.
- [ ] **Passo 5:** commit `feat(quiosque): busca por texto e por valor de bancada`.

### Tarefa 4: permissões do anônimo, controller, layout e telas de leitura

**Arquivos:**
- Criar `src/Command/Kiosk/SetupKioskPermissionsCommand.php`, com o nome `partdb:kiosk:setup-permissions`.
- Criar `src/Controller/KioskController.php`.
- Criar `templates/kiosk/_layout.html.twig`, `home.html.twig`, `list.html.twig`, `part.html.twig`, `_card.html.twig` e `_keyboard.html.twig`.
- Criar `assets/kiosk.js` e `assets/css/kiosk.css`. Em `webpack.config.mjs`, adicionar `.addEntry('kiosk', './assets/kiosk.js')`.
- Criar `assets/controllers/kiosk/keyboard_controller.js` e `idle_controller.js`.
- Modificar `translations/messages.en.xlf` e `translations/messages.pt_BR.xlf` com as chaves `kiosk.*`.
- Testes: `tests/Command/Kiosk/SetupKioskPermissionsCommandTest.php` e `tests/Controller/KioskControllerTest.php`.

**Interfaces:**
- Consome `KioskPartFinder` (Tarefa 3) e `WledHighlightDispatcher` (Tarefa 2).
- O comando liga para o usuário anônimo, via `PermissionManager::setPermission($anon, perm, op, true)`, as permissões `parts.read`, `categories.read`, `storelocations.read`, `footprints.read`, `attachments.list_attachments`, `attachments.show_private=false` e `parts_stock.withdraw`. Também força `false` em `parts.create`, `parts.edit`, `parts.delete`, `parts_stock.add`, `parts_stock.move`, `categories.edit` e `storelocations.edit`. Ele é idempotente e imprime o que mudou.
- Rotas: `kiosk_home` GET `/quiosque`, `kiosk_category` GET `/quiosque/categoria/{id}`, `kiosk_search` GET `/quiosque/busca?q=`, `kiosk_part` GET `/quiosque/peca/{id}` e `kiosk_highlight` POST `/quiosque/peca/{id}/acender/{lotId}`. Esta última usa CSRF `kiosk_highlight` e devolve JSON `{dispatched:int}`.
- `kiosk_part` chama `dispatchForPart($part)` ao abrir. O layout não estende `base.html.twig`: carrega `theme_fablab`, `app` e `kiosk` e marca `<body data-turbo="false">`, com os controllers `kiosk--idle` e `kiosk--keyboard`.
- O `idle_controller` volta para `kiosk_home` depois de 60 s sem `pointerdown` ou `keydown`. Na própria home ele não faz nada.

- [ ] **Passo 1: escrever os testes que falham.**
  - Teste do comando: depois de rodar, `PermissionManager::inherit($anon, 'parts_stock', 'withdraw') === true`, `inherit($anon, 'parts', 'edit') === false` e uma segunda execução sai com código 0.
  - Testes do controller, como anônimo e depois de rodar o comando no `setUp`:
    - `testHomeShowsTopCategories`: GET `/pt_BR/quiosque` dá 200 e contém o nome da categoria e a contagem.
    - `testSearchPage`: `/pt_BR/quiosque/busca?q=4k7` dá 200 e contém "4,7 kΩ".
    - `testPartPageDispatchesHighlight`: GET na peça dá 200 e há 1 `WledHighlightMessage` em `messenger.transport.async`.
    - `testPartPageWithoutImageOrLots`: dá 200 e contém o texto de `kiosk.stock.not_counted`.
    - `testKioskHasNoAdminChrome`: a resposta não contém `id="navbar"` nem `sidebar`.
    - `testAnonymousCannotEdit`: GET `/pt_BR/part/{id}/edit` como anônimo não dá 200.
- [ ] **Passo 2:** rodar `php bin/phpunit tests/Command/Kiosk tests/Controller/KioskControllerTest.php`. Esperado: FAIL.
- [ ] **Passo 3:** implementar o comando, o controller, os templates, o CSS e o JS conforme a seção "Como funciona" da spec. Valem os alvos de 56 px, os cartões com `attachment_thumbnail` da imagem principal (com placeholder quando não há), as quantidades por `getAmountSum()`, o "não contado" quando algum lote tem `isInstockUnknown()` ou não há lote, `user-select:none` e `touch-action:manipulation` no body, e o botão "Acender de novo" na página da peça, que faz POST para `kiosk_highlight` de cada lote destacável.
- [ ] **Passo 4:** rodar os testes. Esperado: PASS. Rodar também `yarn build`, que deve sair sem erro.
- [ ] **Passo 5:** commit `feat(quiosque): telas de busca, categorias e peça sem login`.

### Tarefa 5: retirada "PEGUEI"

**Arquivos:**
- Modificar `src/Controller/KioskController.php`, `templates/kiosk/part.html.twig` e os `.xlf`.
- Criar `assets/controllers/kiosk/stepper_controller.js`.
- Teste: `tests/Controller/KioskWithdrawTest.php`.

**Interfaces:**
- Rota `kiosk_withdraw` POST `/quiosque/peca/{id}/retirar`, com os campos `lot` (id), `amount` (inteiro ≥ 1) e `_token` (CSRF `kiosk_withdraw_{partId}`).
- A ação usa `denyAccessUnlessGranted('withdraw', $lot)`, `PartLotWithdrawAddHelper::canWithdraw($lot)` e `withdraw($lot, $amount, 'Retirada no quiosque')`, chamados dentro de `withLockedLots([$lot], …)`.
- Em caso de sucesso, faz flash `kiosk.withdraw.success` e redireciona para `kiosk_part` com `?ok=1`. A página mostra "Retirada registrada" e volta ao início depois de 5 s.
- Em caso de erro, faz flash `kiosk.withdraw.error` e redireciona sem mudar nada.
- Lotes retiráveis são os com `canWithdraw` verdadeiro. Com 1 lote, o campo `lot` vai oculto. Com vários, aparece um botão grande por local, e tocar nele chama `kiosk_highlight` com aquele lote. Sem lote retirável, o formulário não é renderizado.
- O `stepper_controller` controla o `−/+`: mínimo 1, máximo igual à quantidade do lote escolhido. Ele desabilita o botão PEGUEI no submit.

- [ ] **Passo 1: escrever os testes que falham**, com um lote de 10 unidades:
  - `testWithdrawReducesStockAndLogs`: POST com `amount=3` deixa o lote com 7, e o log de eventos tem `PartStockChangedLogEntry` com o comentário `Retirada no quiosque`.
  - `testWithdrawRejectsInvalidAmounts`: `amount` 0, -1, 11 e `lot` de outra peça mantêm o lote com 10.
  - `testWithdrawRequiresCsrf`: um token inválido mantém 10. Reenviar o mesmo POST depois do sucesso também não retira de novo. Para isso, o token é invalidado com `$csrf->refreshToken()` após o uso.
  - `testWithdrawForbiddenWithoutPermission`: sem rodar o comando de permissões, o POST dá 403.
  - `testNoFormWhenStockUnknown`: um lote com `instock_unknown` faz a página não ter o botão PEGUEI.
- [ ] **Passo 2:** rodar o teste. Esperado: FAIL.
- [ ] **Passo 3:** implementar.
- [ ] **Passo 4:** rodar `php bin/phpunit tests/Controller/KioskWithdrawTest.php tests/Controller/KioskControllerTest.php`. Esperado: PASS.
- [ ] **Passo 5:** commit `feat(quiosque): retirada PEGUEI sem login`.

### Tarefa 6: documentação de uso e teste no navegador

**Arquivos:**
- Criar `docs/usage/kiosk.md`.

- [ ] **Passo 1:** escrever o documento em pt_BR com três partes:
  - **Ativar:** `docker compose exec -u www-data partdb php bin/console partdb:kiosk:setup-permissions`.
  - **Abrir a tela:** Chromium com `--kiosk --noerrdialogs --disable-pinch --overscroll-history-navigation=0 http://192.168.1.20:4000/pt_BR/quiosque`.
  - **Voltar atrás:** como reverter as permissões do anônimo pela interface de usuários.
- [ ] **Passo 2:** com Playwright, tirar screenshots de início, lista, busca `4k7`, peça e retirada em 1024×768 e 1920×1080. Conferir que nada fica cortado e que os alvos têm ≥ 56 px. Os screenshots não entram no commit.
- [ ] **Passo 3:** rodar a suíte inteira `php bin/phpunit`. Esperado: sem falhas novas em relação ao `master`.
- [ ] **Passo 4:** commit `docs(quiosque): como ativar e abrir o quiosque`.
