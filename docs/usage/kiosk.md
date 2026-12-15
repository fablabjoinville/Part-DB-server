# Quiosque touch

O quiosque é uma tela simples para telão ou tablet no laboratório, sem login. A pessoa busca o componente, vê a gaveta acender (via [Electrodrawer](electrodrawer.md)) e registra a retirada com o botão PEGUEI. Ela não consegue editar nenhum cadastro.

Telas (todas sob `/pt_BR/quiosque`): início, lista por categoria, busca (inclusive por valor, como `4k7`), página da peça e confirmação da retirada. Depois de 60 segundos sem toque, a tela volta ao início.

## Ativar

O quiosque usa o usuário anônimo do Part-DB. Dê a ele só as permissões necessárias com o comando abaixo, no servidor do laboratório (pasta `/apps/PartDB`). O `tee` guarda a saída num arquivo, que você vai usar para voltar atrás:

```bash
docker compose exec -T -u www-data partdb php bin/console partdb:kiosk:setup-permissions | tee ~/kiosk-perms-$(date +%F).txt
```

O comando pode ser repetido sem problema. Ele permite ao anônimo:

- ler peças, categorias, locais de armazenamento, footprints e a lista de anexos;
- retirar estoque (`parts_stock.withdraw`).

E nega criar, editar e apagar peças, editar categorias e locais, adicionar ou mover estoque e ver anexos privados. As outras permissões do anônimo ficam como estavam. O comando mostra uma tabela com o que mudou (antes e depois), e o `tee` salva essa tabela em `~/kiosk-perms-AAAA-MM-DD.txt`. Guarde esse arquivo.

## Abrir a tela

Nunca faça login no Part-DB no computador do quiosque. Com login, a tela passa a ter as permissões dessa pessoa, e qualquer um que tocar nela age em nome dela.

No computador ligado à tela, abra o Chromium em modo quiosque:

```bash
chromium --kiosk --noerrdialogs --disable-pinch --overscroll-history-navigation=0 http://192.168.1.20:4000/pt_BR/quiosque
```

O teclado é da própria página (letras, números, vírgula e as teclas `p` `n` `µ` `k` `M` `Ω` `F`), então o teclado do sistema não aparece. Para sair do modo quiosque, use `Alt+F4` com um teclado físico.

## Voltar atrás

Para desligar o quiosque, tire as permissões do anônimo pela interface:

1. Entre como administrador.
2. Vá em **Ferramentas > Sistema > Usuários** e abra o usuário `anonymous`.
3. Na aba **Permissões**, volte cada linha do arquivo `~/kiosk-perms-AAAA-MM-DD.txt` salvo na ativação para o valor da coluna `Before` (`allow` = "Permitido", `deny` = "Proibido", `inherit` = "Herdar do grupo (pai)"). São estas linhas, mais as leituras ligadas junto (veja abaixo):
   - **Peças**: ler, criar, editar e apagar;
   - **Categorias** e **Locais de armazenamento**: ler e editar;
   - **Footprints**: ler;
   - **Anexos**: listar anexos e ver anexos privados;
   - **Estoque de peças**: retirar, adicionar e mover.
4. Salve.

O arquivo lista todas as permissões que o comando mudou, inclusive as leituras que ele liga junto porque a leitura de peças depende delas.

Sem a permissão de leitura de peças, todas as telas do quiosque mostram "Indisponível" (erro 403), sem pedir login. Sem `parts_stock.withdraw`, o botão PEGUEI some e a retirada é recusada com 403.
