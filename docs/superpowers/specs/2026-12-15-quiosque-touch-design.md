# Quiosque touch do Part-DB: design

Data: 2026-12-15. Fork: fablabjoinville/Part-DB-server.

## Intenção e por quê

O lab vai ter uma tela touch sempre ligada onde **qualquer pessoa** encontra um
componente e descobre onde ele está, sem precisar conhecer o Part-DB. A interface
padrão tem informação demais para isso: árvore lateral, menus de edição, abas de
preço e histórico, e botões pequenos para o dedo. O quiosque mostra só o necessário,
que é a peça, onde ela está e quanto tem, e acende a gaveta do Electrodrawer.

Depois de contar o estoque, o quiosque também serve de inventário: quem pega um
componente registra a retirada ali mesmo.

## Objetivos

- Achar um componente em poucos toques, por categoria ou por busca.
- Tocar no componente acende a gaveta (WLED), usando o que já existe.
- Registrar uma retirada ("Peguei N") sem login nem identificação.
- Uso confortável no touch: alvos grandes, sem hover, sem menus pequenos.
- Voltar sozinho para o início quando ninguém está usando.

## Fora do escopo (agora)

- Saber **quem** retirou. Foi decisão do usuário, porque dificultaria o uso.
- Adicionar estoque, mover lotes, contagem e edição de cadastro: tudo isso continua
  na interface normal, com login de administrador.
- Preços, fornecedores, histórico, projetos e BOM. A visão futura de "listar um
  projeto e ver o que o lab tem" é outro projeto.

## Anti-objetivos (seria fracasso mesmo funcionando)

- O quiosque continuar confuso ou parecido com a tela de administração.
- Alguém conseguir editar ou apagar cadastro pelo quiosque.
- Exigir login ou cadastro de cada pessoa para usar.
- Mudanças no quiosque quebrarem a interface normal, ou vice-versa.

## Restrições

- Roda dentro do fork do Part-DB (Symfony 7.4, Twig, Stimulus e Bootstrap 5,
  com o tema `fablab`) e é publicado junto com ele no CT 100 (192.168.1.20:4000).
- Só na LAN. Não há acesso externo.
- O fork recebe atualizações do upstream. O código do quiosque fica em arquivos
  próprios para os merges futuros não conflitarem.
- Interface em pt_BR. As chaves de tradução também ganham texto em inglês.
- A política de CSP do Part-DB obriga o JS a ficar em controllers Stimulus, sem
  script inline. Foi por isso que o destaque do WLED foi movido para Stimulus.

## Abordagens consideradas

1. **Só permissões e CSS sobre as telas atuais.** É barato e quase não exige
   manutenção, mas continua sendo a tela do Part-DB, com o modal de retirada
   pequeno e cheio de campos. Não resolve o excesso de informação na página da peça.
2. **Telas próprias de quiosque dentro do fork** (**escolhida pelo usuário**). As
   páginas novas em `/quiosque` reaproveitam a busca, o destaque WLED e o serviço
   de retirada. Dão controle total do visual touch, usam o mesmo login e as mesmas
   permissões e são publicadas junto com o fork. O custo é conferir essas páginas
   a cada atualização do upstream, um risco baixo porque elas ficam em arquivos
   separados.
3. **App separado consumindo a API.** Ficaria independente do upstream, mas o
   token ficaria exposto no navegador do quiosque, seria mais um serviço para
   hospedar, e o destaque e a retirada teriam de ser refeitos.

## Como funciona (decidido)

### Hardware

- A tela é um monitor touch **Bematech**, ligado a um computador com navegador em
  tela cheia. *Decisão do construtor, a confirmar:* o projeto parte do formato
  típico desses monitores, 15" em 1024×768 na horizontal, e precisa funcionar bem
  de 1024×768 até 1920×1080. O sistema operacional é desconhecido, por isso a
  página usa o próprio teclado na tela e marca os campos com `inputmode="none"`,
  o que impede o teclado do sistema de abrir por cima, se ele existir.

### Acesso (decidido pelo usuário: sem login)

- Rotas em `/{_locale}/quiosque/...`, com controller e templates próprios.
- O quiosque funciona **sem login**. O usuário **anônimo** do Part-DB recebe
  leitura de peças, categorias, locais, anexos e parâmetros, mais
  `parts_stock.withdraw`, e nada além disso: sem edição, sem criação e sem acesso
  ao sistema. Com isso o login nunca expira e ninguém precisa entrar de novo.
- Consequência aceita pelo usuário: qualquer pessoa na rede do lab também
  consegue retirar estoque pela interface normal sem login. Como a retirada já é
  anônima no quiosque, o risco é o mesmo.
- As permissões do anônimo são configuradas por um passo documentado ou por um
  comando, nunca à mão sem registro. Ver "Fica a critério".
- Quem tem login normal (admin) também abre `/quiosque` para testar. A interface
  normal não muda.

### Tela inicial

```
┌──────────────────────────────────────────────┐
│  FABLAB  ·  O que você procura?   [🔍______] │
│                                              │
│  [Resistores] [Capacitores] [LEDs] [CIs] ... │
└──────────────────────────────────────────────┘
```

- Campo de busca grande no topo.
- Blocos grandes com as categorias de primeiro nível que têm peças, mostrando o
  nome e quantas peças existem, somando as das subcategorias.
- Tocar numa categoria lista todas as peças dela e das subcategorias, numa lista
  única. Não há navegação por níveis.

### Resultados (categoria ou busca)

```
┌──────────────────────────────────────────────┐
│ ← voltar     Resistores (31)                 │
│ [arte] 4,7 kΩ ±5%    Gaveta E35   ● 120 un.  │
│ [arte] 47 kΩ ±5%     Gaveta E36   ● 80 un.   │
└──────────────────────────────────────────────┘
```

- Cartões grandes com a imagem principal, o nome, o(s) local(is) e a quantidade
  total. Quando a quantidade é desconhecida ou não há lote, o cartão mostra "não
  contado".
- Tocar no cartão abre a peça.

### Busca

- Procura no nome, na descrição e nas tags, como a busca normal do Part-DB.
- Também entende **valores escritos do jeito de bancada**: `4k7`, `4,7k`, `4.7k`,
  `4700`, `4,7 kΩ`, `5M6`, `100n`, `4n7`, `10µ` e `22p` são lidos como número com
  prefixo SI (p, n, µ/u, m, k, M, G) e unidade opcional (Ω/ohm, F, H).
- Esse número é comparado só com o `value_typical` de parâmetros cuja unidade é
  uma grandeza elétrica: Ω, F ou H. Hoje os resistores guardam o valor na unidade
  base, por exemplo `4700` com unidade `Ω`. Quando o texto digitado traz unidade,
  só parâmetros dessa unidade entram. Parâmetros em `%`, como a Tolerância, nunca
  entram, então digitar `5` não traz todos os resistores de 5%.
- A comparação tolera erro de arredondamento de float (relativo, 1e-6).
  Exemplo: `4k7` encontra "Resistor 4,7 kΩ ±5%".

### Página da peça

```
┌──────────────────────────────────────────────┐
│  [ARTE GRANDE]   Resistor 4,7 kΩ ±5%         │
│                  Gaveta E35 (acesa)          │
│                  120 unidades                │
│        [ − ]  3  [ + ]   [ PEGUEI ]          │
│ ← voltar                                     │
└──────────────────────────────────────────────┘
```

- Mostra a imagem grande, o nome, a descrição curta, onde está e a quantidade.
- Ao abrir a página, a gaveta acende pela mesma lógica que a página normal da
  peça já usa: uma mensagem `WledHighlightMessage` por lote com local configurado.
  Um botão "Acender de novo" repete o comando.
- **Retirada:** um contador `−/+`, que começa em 1, e o botão **PEGUEI**.
  - Se houver 1 lote retirável, a retirada sai dele.
  - Se houver vários lotes, a pessoa escolhe a gaveta tocando no local, que acende
    aquela gaveta.
  - Se não houver lote, ou a quantidade for desconhecida, o botão fica escondido
    e a tela mostra "Estoque ainda não contado".
  - A retirada usa o serviço existente (`PartLotWithdrawAddHelper::withdraw`) com o
    comentário "Retirada no quiosque", então fica no log de eventos.
  - Não dá para tirar mais do que existe no lote.
  - Depois de confirmar, aparece a mensagem grande "Retirada registrada" e a tela
    volta ao início em alguns segundos.

### Comportamento de quiosque

- Layout próprio, sem navbar, sem barra lateral e sem rodapé do Part-DB. Mantém as
  cores e as fontes do tema FabLab.
- Alvos de toque com pelo menos 56 px, sem nada que dependa de hover, sem zoom por
  pinça acidental e sem seleção de texto.
- Volta ao início depois de **60 s** sem toque.
- **Teclado na tela** próprio da página, com letras, números, `,` e as teclas de
  valor `p` `n` `µ` `k` `M` `Ω` `F`, para não depender do sistema operacional.
- No retorno ao início por inatividade, a busca e o contador são zerados. A
  gaveta apaga sozinha pelo tempo de destaque já configurado no WLED.

## Fica a critério de quem construir

- Nomes de classes, rotas e arquivos, e como extrair `dispatchWledHighlight` de
  `PartController` para um serviço reutilizável sem mudar o comportamento atual.
- Detalhes visuais dentro do tema FabLab.
- Como implementar a busca por valor (no PHP, sobre o parâmetro `value_typical`).
- Testes: funcionais (WebTestCase) para as rotas e as permissões do quiosque, e
  unitários para o parser de valores (`4k7` → 4700).
- Como aplicar as permissões do usuário anônimo: um comando de console
  idempotente (preferível) ou um passo documentado.
- Lotes com dono, unidades decimais e mistura de lotes contados e não contados:
  o construtor segue as regras do `PartLotWithdrawAddHelper`. Só lotes em que
  `canWithdraw` vale `true` entram.
