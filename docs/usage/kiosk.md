# Quiosque touch

O quiosque é uma tela simples para telão ou tablet no laboratório, sem login. A pessoa busca o componente, vê a gaveta acender (via [Electrodrawer](electrodrawer.md)) e registra a retirada com o botão PEGUEI. Ela não consegue editar nenhum cadastro.

Telas (todas sob `/pt_BR/quiosque`): início, lista por categoria, busca (inclusive por valor, como `4k7`), página da peça e confirmação da retirada. Depois de 60 segundos sem toque, a tela volta ao início.

## Ativar

O quiosque usa o usuário anônimo do Part-DB. Dê a ele só as permissões necessárias com o comando abaixo, no servidor do laboratório (pasta `/apps/PartDB`):

```bash
docker compose exec -u www-data partdb php bin/console partdb:kiosk:setup-permissions
```

O comando pode ser repetido sem problema. Ele permite ao anônimo:

- ler peças, categorias, locais de armazenamento, footprints e a lista de anexos;
- retirar estoque (`parts_stock.withdraw`).

E nega explicitamente criar, editar e apagar peças, editar categorias e locais, adicionar ou mover estoque e ver anexos privados. Ele mostra uma tabela com o que mudou (antes e depois).

## Abrir a tela

No computador ligado à tela, abra o Chromium em modo quiosque:

```bash
chromium --kiosk --noerrdialogs --disable-pinch --overscroll-history-navigation=0 http://192.168.1.20:4000/pt_BR/quiosque
```

O teclado é da própria página (letras, números, vírgula e as teclas `p` `n` `µ` `k` `M` `Ω` `F`), então o teclado do sistema não aparece. Para sair do modo quiosque, use `Alt+F4` com um teclado físico.

## Voltar atrás

Para desligar o quiosque, tire as permissões do anônimo pela interface:

1. Entre como administrador.
2. Vá em **Sistema > Usuários** e abra o usuário `anonymous`.
3. Na aba **Permissões**, volte as linhas abaixo para "Herdar" (ou para o valor que você usava antes):
   - **Peças**: ler, criar, editar e apagar;
   - **Categorias** e **Locais de armazenamento**: ler e editar;
   - **Footprints**: ler;
   - **Anexos**: listar anexos e ver anexos privados;
   - **Estoque das peças**: retirar, adicionar e mover.
4. Salve.

A tabela que o comando `partdb:kiosk:setup-permissions` mostrou ao ser executado lista o valor anterior de cada permissão, caso você queira restaurar exatamente. Sem a permissão de leitura de peças, o quiosque passa a responder "acesso negado".
