# Gestão de Entregas — acompanhamento, métricas e relatórios · CheckFood / PagFood

> Status: **plano** (2026-10-20). Nada daqui está implementado, exceto o que a §1 lista como existente.
> Objetivo: o dono (admin) acompanhar o que está acontecendo nas entregas, ver volumes e métricas do
> departamento e, no futuro, gerar relatórios.
> Base: entrega por sessão `type=entrega` ([CONTA_CLIENTE.md](CONTA_CLIENTE.md) §7, [ARQUITETURA.md](ARQUITETURA.md)).

---

## 0. Recomendação e prioridade

**Painel e relatórios: depois do teste de campo.** Hoje não há pedido real para mostrar, e o teste de campo
ainda vai mexer no fluxo (etapas, quem aperta o quê, prazos). Construir telas agora seria refazê-las.

**Exceção — Fase 0 antes do teste de campo (~1 dia).** Relatório só existe sobre dado registrado: o que o
teste de campo não gravar (quem aceitou, quando a cozinha terminou, o prazo prometido, por que cancelou) não
dá para recuperar depois. A Fase 0 também corrige quatro distorções que **já existem** nos relatórios atuais
(§2.1), com ou sem painel novo.

| Fase | O quê | Quando | Esforço |
|---|---|---|---|
| **0** | Registro dos eventos + correções nos relatórios atuais | **antes do teste de campo** | ~1 dia |
| 1 | Admin → Entregas **Ao vivo** + card no Dashboard | logo após o teste de campo | ~2 dias |
| 2 | **Métricas** do período + **Histórico** com linha do tempo | com algumas semanas de dados | ~3 dias |
| 3 | **Relatórios** (exportação, fechamento diário, envio automático), entregadores, avaliação | quando houver demanda | por item |

---

## 1. O que já existe (base para tudo)

| Dado | Onde | Serve para |
|---|---|---|
| Criação, aceite, saída, entrega, encerramento | `sessions_app.created_at / accepted_at / dispatched_at / delivered_at / closed_at` | tempos por etapa |
| Etapa atual | `DeliveryService::stage()` (aguardando_pagamento, aguardando, em_preparo, a_caminho, entregue, cancelado) | ao vivo |
| Endereço, bairro, referência, observação | `sessions_app.delivery_address` (JSON), `delivery_notes` | geografia |
| Ponto, distância, origem e precisão do ponto | `delivery_lat/lng`, `delivery_distance_km`, `delivery_location_source/accuracy_m` | mapa, faixas de distância |
| Taxa cobrada | `sessions_app.delivery_fee` | financeiro |
| Forma de pagamento escolhida, troco | `payment_method_chosen`, `change_for` | financeiro, acerto |
| Itens e preços | `orders` (`origin=delivery`, `table_id` nulo) + `order_items` | faturamento, produtos |
| Cancelamento | `orders.status=cancelado` + `cancel_reason` (texto livre) | qualidade |
| Pagamentos (PIX pelo app, acerto no caixa) | `payments` (`session_id`, `method`, `amount` com a taxa, `paid_at`) | financeiro, tempo do PIX |
| Cliente | `sessions_app.user_id` → conta do cliente | novos × recorrentes |

Telas que já existem: **Caixa → Entregas** (operação, atualiza a cada 15 s, mostra as encerradas do dia) e o
selo "🛵 Entrega" no KDS. No admin, **Dashboard**, **Desempenho** e **Equipe** não separam entrega de mesa.

---

## 2. Lacunas encontradas no código

### 2.1 Distorções que já existem hoje (corrigir na Fase 0)

1. **Fuso horário.** A aplicação roda em UTC (`config/app.php`), e os relatórios filtram e agrupam por dia
   com `whereDate`/`DATE()`. Em Belém (UTC−3), **tudo depois das 21h cai no dia seguinte**: o jantar fica
   partido entre dois dias no Dashboard ("Hoje" e período). O mesmo vale para "encerradas hoje" no caixa
   (`now()->startOfDay()` é meia-noite UTC).
2. **Desempenho mistura entrega com salão.** No "Saiu para entrega", o `DeliveryService::dispatch()` marca o
   pedido como `entregue` (`delivered_at` = hora da saída) e preenche `ready_at` se a cozinha não marcou.
   Resultado: o tempo de balcão da entrega entra como "pronto → entregue" (que o painel atribui ao **garçom**),
   e o preparo aparece zerado quando a cozinha pulou a etapa.
3. **Equipe (KPIs) conta entrega como "sem garçom".** A entrega não tem `waiter_id` (é aceita no caixa), então
   esses pedidos entram como órfãos no ranking de garçons.
4. **Faturamento não bate.** O Dashboard soma itens (sem a taxa de entrega), mas o resumo por forma de
   pagamento usa `payments` (com a taxa). Com entregas, os dois totais divergem e ninguém sabe o porquê.

### 2.2 Dados que não são registrados (sem eles, não há relatório depois)

| Falta | Por que importa | Fase |
|---|---|---|
| Quem aceitou / despachou / cancelou | responsabilidade, desempenho da equipe | 0 |
| Quando foi cancelada e em que etapa | separar "recusada" de "cancelada depois de aceita" e de "PIX não pago" | 0 |
| Motivo do cancelamento em categorias | hoje é texto livre — não dá para agrupar | 0 |
| Quando a cozinha terminou **de fato** | o despacho sobrescreve `ready_at`; sem isso não há tempo de cozinha × balcão | 0 |
| Prazo prometido ao cliente | `delivery_eta_minutes` muda na configuração; sem fotografia no pedido, não dá para medir "no prazo" | 0 |
| Quem levou (entregador) | entregas e tempo por entregador; acerto do dinheiro que ele recebeu | 3 |
| Demanda fora da área | cotações "fora da área" não são guardadas — é o dado para decidir aumentar o raio | 3 |
| Avaliação do cliente | qualidade percebida da entrega | 3 |

Limitação aceita: `delivered_at` é o clique no caixa, não o momento real da entrega. Só melhora com o
entregador confirmando pelo próprio celular (Fase 3).

---

## 3. Fase 0 — registrar agora (antes do teste de campo)

### 3.1 Linha do tempo da entrega: `delivery_events` (append-only)

Uma tabela de eventos em vez de mais colunas soltas: registra **quem e quando** em cada passo, aceita
eventos novos sem migration (entregador, avaliação…) e vira a linha do tempo do Histórico e a trilha de auditoria.

```
delivery_events
  id, restaurant_id (BelongsToRestaurant), session_id
  type        string(30)   — criado | pix_pago | aceito | cozinha_pronta | saiu | entregue
                              | encaminhado_caixa | acertado | cancelado
  user_id     nullable     — funcionário que agiu (null = sistema/cliente)
  payload     json null    — ex.: cancelado {reason_code, reason, stage}; saiu {kitchen_done}
  created_at
  index (restaurant_id, created_at), index (session_id)
```

Onde gravar (pontos únicos, já centralizados):
- `DeliveryService::place()` → `criado` (payload: forma de pagamento, taxa, distância, origem do ponto).
- `PaymentService::confirmFromGateway()` quando a sessão é entrega → `pix_pago`.
- `DeliveryService::accept()` → `aceito`, `dispatch()` → `saiu`, `markDelivered()` → `entregue` e
  `encaminhado_caixa` ou `acertado` (pago pelo app), `cancel()` → `cancelado`.
- Acerto no caixa (`CaixaController::confirmPayment` de sessão `entrega`) → `acertado`.
- `cozinha_pronta`: quando o último pedido da entrega fica `pronto` (na transição do pedido), **antes** de o
  despacho preencher `ready_at`. Isso resolve a lacuna "quando a cozinha terminou".

As colunas de tempo atuais (`accepted_at` etc.) continuam — são o atalho para consultas rápidas; os eventos
completam com quem agiu e o que não tem coluna.

### 3.2 Fotografias no pedido

- `sessions_app.delivery_eta_minutes` — copia o prazo configurado no momento do pedido.

### 3.3 Cancelamento com motivo em categoria

No caixa, o "Recusar/Cancelar" passa de `prompt()` para uma escolha (mais texto opcional):
`cliente_desistiu` · `endereco_problema` · `item_indisponivel` · `pix_nao_pago` · `sem_entregador` ·
`fora_do_horario` · `outro`. Vai em `payload.reason_code`; o texto continua em `orders.cancel_reason`.

### 3.4 Correções das distorções (§2.1)

1. **Fuso por restaurante:** `restaurants.timezone` (padrão `America/Belem`; cada tenant pode estar em outro
   estado — Manaus é UTC−4). **O armazenamento continua em UTC.** Os relatórios convertem os limites do
   período (início e fim do dia **local** → UTC) e agrupam por dia local no PHP. `CONVERT_TZ` não é usado
   (exige as tabelas de fuso do MariaDB). Vale para o Dashboard, o caixa e tudo que vier depois.
2. **Desempenho e Equipe:** filtrar `origin != 'delivery'` (salão). A entrega ganha as métricas próprias da Fase 2.
3. **Dashboard:** separar faturamento **Mesa × Entrega** e mostrar "Taxas de entrega" como linha própria —
   aí itens + taxas = pagamentos.
4. Índice `sessions_app (restaurant_id, type, created_at)` para as consultas por período.

Critério de pronto da Fase 0: no teste de campo, toda entrega tem a linha do tempo completa (quem/quando),
o prazo prometido, o motivo em categoria quando cancelada, e o "Hoje" do Dashboard fecha às 23h59 locais.

---

## 4. Fase 1 — Admin → Entregas **Ao vivo**

Nova página no admin (menu "🛵 Entregas"), **somente leitura**: operar continua no app Caixa — duas telas
disputando o mesmo botão geram conflito. Cada card tem "Abrir no Caixa".

- **Contadores por etapa** com o tempo do mais antigo: aguardando PIX · novas · em preparo · a caminho ·
  aguardando acerto.
- **Alertas** (limites configuráveis por restaurante, com padrões razoáveis):
  - nova sem aceite há mais de **5 min**;
  - PIX pendente há mais de **30 min** (venceu);
  - a caminho além do **prazo prometido**;
  - aguardando acerto há mais de **20 min** (dinheiro com o entregador e não acertado).
- **Mapa** (Leaflet já está no admin): loja + pins das entregas ativas, coloridos por etapa.
- **Resumo do dia** (dia local): pedidos, entregues, canceladas, faturamento (itens + taxas), tempo médio.
- Atualização a cada 15 s (mesmo padrão do caixa); sem WebSocket por ora.
- **Dashboard:** card "Entregas hoje" (pedidos, entregues, faturamento, tempo mediano) com link para a página.

Endpoint: `GET /api/admin/deliveries/live` → entregas abertas (etapa, tempo na etapa, alertas, ponto) + resumo do dia.

---

## 5. Fase 2 — **Métricas** e **Histórico**

### 5.1 Definições (o contrato dos números)

Período em **dia local** do restaurante. Tempos em minutos, com **mediana e p90**: com poucos pedidos, a média
engana (uma entrega de 2 h distorce o dia inteiro).

**Volume**
| Métrica | Definição |
|---|---|
| Pedidos de entrega | sessões `type=entrega` criadas no período |
| Entregues | com `delivered_at` |
| Recusadas | canceladas **sem** `accepted_at` (exceto PIX não pago) |
| Canceladas após aceite | canceladas **com** `accepted_at` |
| PIX não pago | `pix`, nenhum pagamento pago, cancelada/vencida — mede **abandono**, não a operação |
| Taxa de cancelamento | (recusadas + canceladas após aceite) ÷ pedidos (sem os PIX não pagos) |

**Financeiro**
| Métrica | Definição |
|---|---|
| Faturamento de itens | Σ itens das entregas entregues (pedidos não cancelados) |
| Taxas cobradas | Σ `delivery_fee` das entregues |
| Total / ticket médio | itens + taxas; total ÷ entregues |
| Por forma de pagamento | `payments` pagos das sessões de entrega: PIX pelo app × dinheiro × cartão |
| Entregas grátis | entregues com taxa 0 (com zonas: dentro do raio grátis) |
| Taxa renunciada (estimada) | entregas grátis × `delivery_fee` — quanto o frete grátis "custa" |

**Tempos** (cada etapa com dono claro)
| Etapa | De → até | Responsável |
|---|---|---|
| Pagamento do PIX | criado → `pix_pago` | cliente |
| Aceite | criado (ou `pix_pago`) → `aceito` | caixa |
| Cozinha | `aceito` → `cozinha_pronta` | cozinha |
| Balcão | `cozinha_pronta` → `saiu` | expedição / entregador |
| Rota | `saiu` → `entregue` (clique) | entregador |
| **Total** | criado → `entregue` | — |
| **No prazo** | % com total ≤ `delivery_eta_minutes` (fotografado) | — |

**Geografia:** por bairro (`delivery_address.district`, normalizado: caixa, acentos e espaços), por faixa de
distância (0–1, 1–2, 2–3, 3–5, 5+ km), mapa de pontos (as entregues do período), % do ponto por GPS × marcado
à mão × sem ponto, e precisão mediana do GPS.

**Clientes:** clientes únicos, novos (primeira entrega da vida no período) × recorrentes, pedidos por cliente,
top 10.

**Horário:** pedidos por hora × dia da semana (mapa de calor) — base para escala de entregador e horário de entrega.

**Equipe:** aceites por funcionário, tempo de aceite por funcionário, cancelamentos por motivo.

### 5.2 Telas

- **Métricas:** filtro de período (hoje, 7 dias, 30 dias, mês, personalizado) + cartões de KPI com comparação
  com o período anterior + gráficos (Chart.js, já usado em Desempenho: barras por dia, funil, mapa de calor)
  + mapa de pontos.
- **Histórico:** lista filtrável (período, etapa final, bairro, forma de pagamento, cliente) → detalhe com a
  **linha do tempo** (`delivery_events`): "19:02 pedido · 19:03 PIX pago · 19:05 aceito por Ana · 19:31
  cozinha pronta · 19:38 saiu · 19:52 entregue". Mostra também itens, valores e o ponto no mapa.

### 5.3 Endpoints (papel `manager`)

```
GET /api/admin/deliveries/metrics?start=&end=      → KPIs, séries por dia, quebras (pagamento, bairro, faixa, hora)
GET /api/admin/deliveries?start=&end=&stage=&...   → histórico paginado
GET /api/admin/deliveries/{session}                → detalhe + linha do tempo
```

---

## 6. Fase 3 — Relatórios e o que vem depois

Em ordem de valor provável (decidir com os dados do teste de campo):

1. **Exportação CSV** (`/api/admin/deliveries/export.csv?start=&end=`): uma linha por entrega, com todos os
   tempos e valores. Abre no Excel/Sheets; não precisa de biblioteca.
2. **Fechamento diário de entregas:** resumo do dia (volume, faturamento, taxas, dinheiro a acertar,
   cancelamentos por motivo) para imprimir na impressora térmica (agente de impressão já existe) ou baixar em PDF.
3. **Entregadores:** cadastro simples (nome, telefone, ativo — sem login no começo), escolha no "Saiu para
   entrega" (vai no evento `saiu`). Abre:
   - entregas e tempo de rota por entregador;
   - **acerto do entregador**: dinheiro recebido na porta, troco levado e taxas a repassar no fim do turno —
     hoje é o maior ponto cego de dinheiro do departamento.
   - Depois: link para o entregador confirmar "entreguei" no próprio celular → `delivered_at` real.
4. **Envio automático:** resumo diário por e-mail/WhatsApp ao dono (o agendador já roda às 03:00 para
   mensalidades; este rodaria de manhã com o dia anterior).
5. **Demanda fora da área:** guardar as cotações `out_of_range` (ponto aproximado, distância, data) → mapa de
   onde há pedido que hoje não atendemos.
6. **Avaliação da entrega:** estrelas + comentário em "Meus pedidos" depois de entregue; entra nas métricas e
   no feedback do admin.
7. **Pré-agregação** (`delivery_daily_stats`, gerada de madrugada): só se o cálculo na hora ficar lento
   (> 1 s em períodos de 90+ dias). No volume esperado (5–10 restaurantes, dezenas a centenas de entregas por
   dia), calcular na hora sobra.

---

## 7. Arquitetura

- **Uma fonte para os números:** `App\Services\Delivery\DeliveryMetrics` (restaurante + período → arrays).
  Os endpoints, a exportação e o envio automático usam o mesmo serviço, então o painel e o relatório nunca
  divergem. Medianas e p90 calculados no PHP (MariaDB não tem mediana nativa e o volume é pequeno).
- **Período local:** um helper converte "dia local" em intervalo UTC com `restaurants.timezone`; nenhuma
  consulta nova usa `DATE()`/`whereDate` direto.
- **Multi-tenant:** `delivery_events` com `BelongsToRestaurant`; tudo escopado por `restaurant_id` como o resto.
- **Filiais (futuro):** quando `branches` existir, as métricas ganham o filtro por unidade — os eventos já
  carregam a sessão, então nada se perde.
- **Testes:** cada métrica com teste de definição (dado montado → número esperado), incluindo a virada de
  dia local e o PIX não pago (`php artisan test`, SQLite em memória).

---

## 8. Decisões em aberto (para o dono)

1. Limites dos alertas (5 / 30 / 20 min) servem como padrão?
2. A lista de motivos de cancelamento (§3.3) cobre a realidade do restaurante?
3. O admin só acompanha ou também deve poder **agir** (aceitar/cancelar)? Recomendação: só acompanhar.
4. Entregadores: próprios, terceirizados por app ou os dois? Isso muda o "acerto do entregador".
5. Fuso padrão para novos restaurantes: `America/Belem`?
