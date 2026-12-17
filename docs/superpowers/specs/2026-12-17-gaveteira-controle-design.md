# Tela de controle da gaveteira (Electrodrawer) — design curto

Data: 2026-12-17 · Branch: `gaveteira-controle`

## Intenção

Controlar os LEDs da gaveteira na mão, de dentro do Part-DB, sem precisar abrir
uma peça. Hoje o LED só acende como efeito colateral de abrir a página de uma
peça com lote numa gaveta `[Letra][Número]`.

## Objetivos

- Página **Ferramentas → Gaveteira** (`/{locale}/gaveteira`), só para usuário logado.
- Grade A–F desenhada a partir do `rowConfig` das configurações WLED
  (largura da linha = 60 / `perDrawer`: F–C 60, B 30, A 12 gavetas).
- Célula de gaveta cadastrada mostra o nº de peças nela; não cadastrada aparece esmaecida mas clicável.
- Tocar na célula acende a gaveta; tocar no rótulo da linha acende a linha inteira.
- Cor, efeito e duração escolhidos na tela (padrões = configurações WLED atuais).
  Depois da duração o segmento 1 apaga, como no fluxo atual.
- Barra superior: liga/desliga geral, brilho, presets do WLED (lidos de `/presets.json`)
  e "Apagar destaque" (desliga o segmento 1).
- Navegador nunca fala direto com o WLED: tudo passa por endpoints do Part-DB.

## Não-objetivos

- Editar o mapa de linhas (`rowConfig`) pela tela; continua nas configurações.
- Editar o segmento 0 "FABLAB" (texto rolando) além de trocar preset.
- Acesso no quiosque sem login.

## Abordagens consideradas

1. **Endpoints no servidor + Stimulus (escolhida).** Controller Symfony com rotas
   JSON (POST) que chamam o WLED via `HttpClient`; página Twig + controller Stimulus.
   Reaproveita o cálculo de coordenadas do `WledHighlightHandler` e o restore agendado.
2. Navegador chamando o WLED direto: mais simples, mas o WLED não manda CORS,
   só funciona na LAN e expõe o IP; descartada.
3. Só links para a UI nativa do WLED: não sabe o que é gaveta; descartada.

## Decisões (minhas, corrigíveis)

- Extrair o cálculo de coordenadas (`resolveSegmentCoords`) para um serviço
  `WledGeometry`, usado pelo handler e pela tela. Coordenadas por nome de célula
  (`E35`) funcionam mesmo sem StorageLocation cadastrada.
- Acender gaveta pela tela é **síncrono** (resposta imediata com sucesso/erro do WLED);
  o apagar continua via `WledRestoreMessage` com `DelayStamp` no worker.
- Permissão: `IS_AUTHENTICATED_REMEMBERED` (login lembrado vale; o anônimo do quiosque não) + `@storelocations.read`. Sem permissão nova.
- Host: `rowConfig[linha].host` > `wledHost` das configurações.
- Textos em pt_BR e en nos arquivos de tradução.

## Restrições

- WLED 16.0.0, matriz 60×6, segmento 1 = ELECTRODRAWER (id fixo).
- Deploy no CT 100 depende do Proxmox (192.168.1.15) acessível; backup + tag de imagem antes, como nos PRs anteriores.

## Fica para quem constrói

Layout fino da grade (rolagem horizontal em tela estreita), nomes das rotas, testes
do serviço de geometria e dos endpoints com HttpClient mockado.
