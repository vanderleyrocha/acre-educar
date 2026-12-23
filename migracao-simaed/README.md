# acre/migracao-simaed

Migração dos dados do SIMAED para o i-Educar. Implementa a decisão D4 do
[plano](https://github.com/vanderleyrocha/acre-planejamento) (seções 4.2 e 5):
área intermediária no PostgreSQL, de-para único de chaves, cargas idempotentes
por etapa e conferência de cada carga.

**Estado: em construção.** A estrutura, a extração, a área intermediária, o
executor de etapas e a conferência básica estão prontos e testados. As etapas
de domínio e de rede (ordens 0 e 1 do plano) estão implementadas, menos as de
avaliação (conceitos, pacotes e divisões), itinerários, habilidades e espaços
físicos. Também estão prontos o ano letivo das escolas (ordem 2), os alunos
(ordem 4, sem responsáveis, endereço e deficiências), as turmas (ordem 5, sem
docentes) e as matrículas e enturmações (ordem 6, sem dependências e
dispensas). As demais entram na ordem do plano.

## Etapas implementadas

| Ordem | Etapa | View do SIMAED | Destino no i-Educar | De-para |
| --- | --- | --- | --- | --- |
| 0 | `turnos` | `turno` | liga a `pmieducar.turma_turno` existente | `turno` |
| 0 | `motivos_encerramento` | `motivo_encerramento` | situação da matrícula; cria `pmieducar.abandono_tipo` para os motivos de abandono | `motivo_encerramento`, `abandono_tipo` |
| 0 | `etapas_ensino` | `etapa` | `pmieducar.tipo_ensino` e `nivel_ensino` (reaproveita pelo nome), `curso` (um por nível), `serie` (uma por etapa) | `etapa`, `curso`, `nivel_ensino`, `tipo_ensino` |
| 0 | `disciplinas` | `disciplina` | `modules.componente_curricular`, nas áreas da BNCC (`modules.area_conhecimento`) pelo código do Censo | `disciplina` |
| 1 | `regionais` | `instituicao` (tipo "Secretaria Municipal de Educação") | `public.regional_types`, um por município | `regional` |
| 1 | `escolas` | `escola` | `cadastro.pessoa`, `cadastro.juridica`, `pmieducar.escola`, `modules.educacenso_cod_escola` | `escola` |
| 1 | `escolas_etapas` | `escola_etapa` | `pmieducar.escola_serie` e `escola_curso`, com os anos letivos das matrículas carregadas | `escola_etapa` |
| 2 | `anos_letivos` | `turma` + `periodo_letivo` | `pmieducar.escola_ano_letivo` e `ano_letivo_modulo`: um ano por escola com turmas; período anual dividido em 4 bimestres de duração igual | `ano_letivo` |
| 3 | `regras_avaliacao` | `pacote_avaliacao` + `divisao_avaliacao` + `programa_pedagogico` + `programa_componente` | `modules.regra_avaliacao` (uma por pacote usado nos anos com turmas), `regra_avaliacao_recuperacao` (recuperações por etapas específicas) e `regra_avaliacao_serie_ano` (pacote dominante da série no ano) | `regra_avaliacao`, `regra_serie_ano` |
| 4 | `alunos` | `aluno` + `aluno_responsavel` | `cadastro.pessoa`, `fisica`, `documento`, `fisica_raca`, `pmieducar.aluno` (RA em `aluno_estado_id`), `modules.educacenso_cod_aluno`; unifica cadastros da mesma pessoa; grava em lote | `aluno` |
| 6 | `matriculas` | `matricula` | `pmieducar.matricula`: situação pelo motivo de encerramento, data de saída, tipo de abandono, última matrícula do aluno; grava em lote | `matricula` |
| 6 | `enturmacoes` | `enturmacao` | `pmieducar.matricula_turma`: sequência, remanejamento e indicadores de saída (transferido, abandono, falecido, reclassificado) | `enturmacao` |
| 7 | `notas` | `nota` + `divisao_avaliacao` + `programa_componente` + `conceito` | `modules.nota_aluno` e `nota_componente_curricular`: bimestres, recuperação semestral como recuperação específica na última etapa que ela recupera, recuperação final na etapa `Rc`, conceito do 1º ano em `nota_arredondada`; em SQL, sem de-para por linha | — (conferência pelo destino) |
| 7 | `faltas` | `falta` + `divisao_avaliacao` + `programa_componente` | `modules.falta_aluno` (por componente) e `falta_componente_curricular`, com faltas menos abonadas, na etapa da divisão de nota | — (conferência pelo destino) |
| 8 | `resultados_componente` | `resultado_componente` + `conceito` | `modules.nota_componente_curricular_media`: média e situação como o SIMAED gravou, com `bloqueada = true` | — (conferência pelo destino) |
| 5 | `turmas` | `turma` + `turma_etapa` + `periodo_letivo` | `pmieducar.turma`, `turma_serie` (multisseriadas) e `turma_modulo` (cursos semestrais); garante a oferta da série na escola | `turma` |
| 5 | `componentes_turma` | `turma_componente` + `programa_componente` + `programa_pedagogico` | `modules.componente_curricular_turma` (componentes de cada turma), `componente_curricular_ano_escolar` (matriz da série) e `pmieducar.escola_serie_disciplina` (matriz na escola), com carga horária, horas por falta, aulas por semana e anos letivos; cria componentes próprios para os itens de nome diferente da disciplina | `turma_componente`, `componente` |

Regras de cada etapa estão no comentário da classe, em `src/Carga/Etapas`. As
tabelas de equivalência (turnos, motivos, modalidades, áreas da BNCC, tipo de
base) ficam em `config/migracao-simaed.php`.

## Fluxo

```text
SIMAED_INTEGRACAO (SQL Server, views integracao.*)
   │  scripts/extrair-views.ps1  (sqlcmd + bcp)
   ▼
<view>.cols + <view>.dat
   │  php artisan acre:simaed:staging <views>
   ▼
schema simaed (PostgreSQL, uma tabela por view, colunas em texto)
   │  php artisan acre:simaed:carregar [etapas]
   ▼
tabelas do i-Educar + acre.de_para_simaed + acre.carga_rejeicao
   │  php artisan acre:simaed:conferir
   ▼
toda linha da área intermediária gravada ou rejeitada com motivo
```

## Uso

1. **Exportar** as views do SIMAED (no computador com o SQL Server):

   ```powershell
   .\scripts\extrair-views.ps1 -Views turno -Saida C:\simaed-dados\extracao
   ```

   Para recortar por ano, use `-Filtro`, por exemplo
   `-Filtro 'ano_letivo = 2025'`. O filtro vale para todas as views da chamada.

2. **Carregar a área intermediária:**

   ```bash
   php artisan acre:simaed:staging turno --dir=C:/simaed-dados/extracao
   ```

   A tabela `simaed.<view>` é recriada a cada carga. A pasta padrão é
   `storage/app/simaed` (`ACRE_SIMAED_DIRETORIO`).

3. **Carregar no i-Educar e conferir:**

   ```bash
   php artisan acre:simaed:carregar          # todas as etapas, na ordem
   php artisan acre:simaed:carregar turnos   # só uma etapa
   php artisan acre:simaed:conferir
   ```

## Vários anos

A área intermediária guarda uma tabela por view, recriada a cada extração.
Por isso, **exporte as views anuais com todos os anos a carregar de uma vez**
e rode todas as etapas. Se cada ano fosse exportado sozinho, a unificação de
alunos não veria os cadastros dos outros anos e a "última matrícula" seria
calculada sem eles. Para os anos já carregados, a carga é idempotente.

```powershell
$anos = 'ano_letivo IN (2024, 2025)'
.\scripts\extrair-views.ps1 -Views turma,matricula -Saida $o -Filtro $anos
.\scripts\extrair-views.ps1 -Views turma_etapa -Saida $o -Filtro "turma_id IN (SELECT turma_id FROM integracao.turma WHERE $anos)"
.\scripts\extrair-views.ps1 -Views turma_componente -Saida $o -Filtro "turma_id IN (SELECT turma_id FROM integracao.turma WHERE $anos)"
.\scripts\extrair-views.ps1 -Views enturmacao -Saida $o -Filtro "matricula_id IN (SELECT matricula_id FROM integracao.matricula WHERE $anos)"
.\scripts\extrair-views.ps1 -Views aluno,aluno_responsavel -Saida $o -Filtro "aluno_id IN (SELECT aluno_id FROM integracao.matricula WHERE $anos)"
```

As views de domínio, rede e calendário (`turno`, `etapa`, `disciplina`,
`motivo_encerramento`, `instituicao`, `escola`, `escola_etapa`,
`periodo_letivo`) são exportadas sem filtro.

## Conferência com o Conecta

O código da matrícula do SIMAED é o mesmo no Conecta (`id_matricula_simaed`),
na área intermediária e no de-para. Isso permite conferir a migração linha a
linha (seção 5.3 do plano):

```bash
# 1. Retrato do Conecta: copia para conecta.matricula as colunas de controle
#    (códigos, escola, turma, etapa, situação e datas), sem dados pessoais.
php artisan acre:conecta:retrato 2025 --env=C:/laragon/www/pedemeia/.env

# 2. Conferência, com relatório em Markdown
php artisan acre:simaed:conferir-conecta 2025 --saida=conferencia-2025.md
```

- As credenciais do Conecta são lidas do `.env` dele na hora (`--env` ou
  `ACRE_CONECTA_ENV`): nada é copiado para a configuração do i-Educar. A
  sessão no MySQL é só de leitura.
- A leitura é feita por PDO, fora das conexões do Laravel: o pacote
  `staudenmeir/laravel-cte`, usado pelo núcleo, troca a conexão MySQL por uma
  classe que chama `setFetchMode()`, que o Laravel 13 não tem mais.
- O relatório traz: cada matrícula classificada (nos dois, só no Conecta, só no
  SIMAED; carregada, rejeitada); se escola, aluno e turma no i-Educar são os
  mesmos do Conecta; situação no Conecta × no i-Educar; e matrículas por escola.

## Decisões de desenho

- **Extração por arquivo, não por conexão.** O PHP do i-Educar não tem driver
  de SQL Server. O `bcp` exporta em UTF-8, com campos separados por `0x1F` e
  linhas por `0x1E`: quebras de linha no conteúdo das aulas não quebram a
  leitura. O `bcp` grava `NULL` como campo vazio e texto vazio como `0x00`, e
  `ArquivoBcp` distingue os dois.
- **Área intermediária só com texto.** Cada view vira `simaed.<view>` com as
  colunas em `text`, carregada por `COPY` em lotes. A tipagem acontece na etapa
  de carga, que rejeita com motivo o que não converter, em vez de travar a
  extração.
- **Uma transação por etapa.** Se a etapa falhar, nada do que ela gravou fica, e
  as etapas seguintes não rodam.
- **Idempotência pelo de-para.** `acre.de_para_simaed` (entidade, id do SIMAED)
  guarda o id do i-Educar. Rodar a etapa de novo atualiza, não duplica. Os ids
  do SIMAED são os mesmos do Conecta (`id_matricula_simaed`, `ra`, `cod_turma`),
  o que permite conferir as cargas linha a linha.
- **Fora da auditoria do núcleo.** Os schemas `acre` e `simaed` não estão entre
  os auditados automaticamente pelo i-Educar. As tabelas do núcleo que as
  etapas gravarem continuam auditadas: para as cargas grandes (notas, faltas,
  frequência), será preciso decidir como tratar a auditoria.
- **Sem dados pessoais nas rejeições e nos avisos.** O campo `detalhe` guarda
  códigos e valores de domínio, nunca nome, CPF ou data de nascimento.
- **Avisos, além de rejeições.** `acre.carga_aviso` guarda o que foi gravado
  mas merece revisão: cadastro unificado, CPF ou INEP descartado por conflito.
- **Unificação conservadora de alunos.** Dois cadastros só se unem com o mesmo
  nome e a mesma data de nascimento (normalizados) e mais uma chave em comum:
  INEP, CPF ou nome da mãe. CPF ou INEP repetidos entre pessoas diferentes são
  descartados de todas, com aviso; o CPF igual ao de uma filiação também.
  Regra em `src/Carga/Pessoas/UnificacaoDeAlunos.php`.
- **Etapas em lote.** A etapa de alunos reserva os ids nas sequências do banco
  e grava com `upsert` em blocos (`tamanho_lote_gravacao`), com a auditoria do
  núcleo suspensa nas tabelas da etapa (`suspender_auditoria`) e o limite de
  memória do PHP elevado para `memoria` (1 GB). Consultas por listas de códigos
  usam junção com o de-para, porque o PostgreSQL aceita no máximo 65.535
  parâmetros por comando.
- **Carga interrompida.** Uma execução que termina sem registrar o fim (erro
  fatal, processo encerrado) é marcada como `interrompida` na próxima execução
  da mesma etapa. Como a etapa roda numa transação, nada dela fica gravado.

## Tabelas

| Tabela | Conteúdo |
| --- | --- |
| `simaed.<view>` | Cópia da view do SIMAED, em texto, recriada a cada extração |
| `acre.extracao_simaed` | Cada carga da área intermediária: view, arquivo, linhas, situação |
| `acre.carga_simaed` | Cada execução de etapa: lidas, gravadas, rejeitadas, situação |
| `acre.de_para_simaed` | Id do SIMAED → id do i-Educar, por entidade |
| `acre.carga_rejeicao` | Linhas rejeitadas, com motivo e detalhe |
| `acre.carga_aviso` | Linhas gravadas que merecem revisão, com tipo, motivo e detalhe |
| `conecta.matricula` | Retrato do Conecta: colunas de controle das matrículas, por ano |
| `acre.retrato_conecta` | Cada retrato do Conecta: ano, banco, linhas, data dos dados |

## Como criar uma etapa

1. Crie uma classe em `src/Carga/Etapas` que estenda `EtapaSimaed`. Se a etapa
   só processa parte da view, sobrescreva `origem()`: a conferência usa essa
   consulta.
2. Em `executar()`, chame `Staging::exigir()`, leia `simaed.<view>` e, para cada
   linha, chame `$carga->lida()` e depois `$carga->gravar()` ou
   `$carga->rejeitar()`.
3. Use o de-para (`DeParaSimaed::buscar()`) para achar registros já carregados
   e as chaves estrangeiras de etapas anteriores.
4. Acrescente a classe em `migracao-simaed.etapas`, na posição certa da ordem.
5. Escreva o teste com uma extração falsa, como em
   `tests/Feature/CargaDominiosRedeTest.php` (a função `acreSimaedExtracao()`,
   em `tests/apoio.php`, grava e carrega a extração).

## Próximas etapas (ordem do plano)

| Ordem | Etapas |
| --- | --- |
| 0 Domínios | conceitos, itinerários, habilidades, sequência entre séries |
| 1 Rede | espaços físicos; endereço, telefone e gestor das escolas (dependem de endereços e pessoas) |
| 2 Calendário | eventos |
| 3 Currículo | componentes optativos, componente pai e "compõe resultado" |
| 4 Pessoas | alunos (depois da unificação), responsáveis, necessidades, servidores |
| 5 Turmas | docentes, auxiliares, aulas previstas e lecionadas |
| 6 Matrículas | dependências, dispensas |
| 7 a 9 | aulas e frequência por aula, pareceres, resultado final da matrícula, históricos |

As conferências contra os snapshots do Conecta entram em `Conferencia` junto
com as etapas de matrícula.

## Testes

```bash
vendor/bin/pest packages/acre/migracao-simaed/tests
```

Os testes de carga usam o banco configurado no `.env`, dentro de transações que
são desfeitas no fim, como os testes do núcleo.

## Primeira execução com dados reais (22/12/2026)

Cópia do SIMAED de 01/12/2025, SQL Server local e PostgreSQL 18 no mesmo
computador:

| View | Linhas | Exportação (bcp) | Área intermediária (COPY) |
| --- | --- | --- | --- |
| `turno` | 6 | < 1 s | junto com as demais: 4 s para as três |
| `escola` | 2.115 | < 1 s | |
| `matricula` (`-Filtro 'ano_letivo = 2025'`) | 162.247 (19 MB) | 2,3 s | |

Conferido contra o SQL Server: total por situação (18 situações), nulos em
`data_encerramento` e `itinerario_id`, alunos distintos (138.148), nulos e
vazios em `escola.email` e acentos. Tudo igual. A etapa de turnos gravou 4 e
rejeitou 2 (os intermediários), com diferença zero na conferência.

**Conexão.** A instância local `.\SIMAED` não aceita conexões de rede: o script
usa `lpc:.\SIMAED` (memória compartilhada) e `-u` no `bcp` para confiar no
certificado do servidor, que o driver ODBC 18 exige.

### Domínios e rede (22/12/2026)

Com `turno`, `motivo_encerramento`, `etapa`, `disciplina`, `instituicao`,
`escola`, `escola_etapa` e `matricula` de 2025 na área intermediária, a carga
completa (`acre:simaed:carregar`) levou 56 s, com diferença zero na conferência:

| Etapa | Lidas | Gravadas | Rejeitadas | Observação |
| --- | ---: | ---: | ---: | --- |
| `turnos` | 6 | 4 | 2 | turnos intermediários 8 e 9 |
| `motivos_encerramento` | 30 | 17 | 13 | motivos sem equivalente, à espera da SEE |
| `etapas_ensino` | 93 | 93 | 0 | 24 cursos |
| `disciplinas` | 36 | 36 | 0 | 6 áreas |
| `regionais` | 22 | 22 | 0 | |
| `escolas` | 2.115 | 585 | 1.530 | 584 em atividade e 1 paralisada com matrícula em 2025; as rejeitadas são extintas ou paralisadas sem matrícula nos anos carregados |
| `escolas_etapas` | 21.855 | 8.635 | 13.220 | rejeitadas: ofertas de escolas fora do recorte |

No i-Educar: 585 escolas, todas com regional (Rio Branco com 153), 141
indígenas; 4.886 ofertas com o ano de 2025.

### Calendário e turmas (22/12/2026)

Com `periodo_letivo`, `calendario_evento`, `turma` e `turma_etapa` de 2025:

| Etapa | Lidas | Gravadas | Rejeitadas | Tempo |
| --- | ---: | ---: | ---: | --- |
| `anos_letivos` | 583 | 583 | 0 | junto com turmas: 94 s na primeira carga |
| `turmas` | 7.609 | 7.608 | 1 (turma sem etapa no SIMAED) | 79 s na recarga |

No i-Educar:

- 583 anos letivos de 2025, em andamento (a cópia é de antes do encerramento);
  580 escolas com 4 bimestres e 3 só com os dois semestres;
- 7.608 turmas, 993 multisseriadas (2.498 linhas em `turma_serie`), 108 em
  local diferenciado (56 prisional e 52 socioeducativo);
- os 3 cursos da EJA ficaram fora do padrão do ano escolar, e suas 1.098
  turmas têm módulos próprios; 1 turma do fundamental e 4 da educação
  especial em período semestral seguem o calendário da escola;
- nenhuma turma de 2025 usa os turnos intermediários (8 e 9).

**Regra que mudou depois da primeira carga.** Na primeira versão, uma única
turma em período próprio tirava o curso inteiro do padrão: o Ensino
Fundamental (4.409 turmas) e a Educação Especial ganharam módulos de turma por
causa de 1 e 4 turmas. Agora vale a maioria (`proporcao_turmas_proprias`), e
cada carga refaz a decisão.

### Alunos (22/12/2026)

Com `aluno` e `aluno_responsavel` dos alunos das matrículas de 2025
(`-Filtro 'aluno_id IN (SELECT aluno_id FROM integracao.matricula WHERE ano_letivo = 2025)'`;
138.148 alunos e 378.754 responsáveis, exportados em 11 s):

| Medida | Valor |
| --- | ---: |
| Códigos do SIMAED lidos e gravados no de-para | 138.148 |
| Alunos no i-Educar (depois da unificação) | 136.445 |
| Cadastros unificados (aviso `unificado`) | 1.703 |
| CPF compartilhado por pessoas diferentes, descartado (aviso `cpf_conflito`) | 482 |
| INEP compartilhado por pessoas diferentes, descartado (aviso `inep_conflito`) | 6 |
| CPF igual ao de uma filiação, descartado (aviso `cpf_descartado`) | 4 |
| Alunos com CPF gravado | 125.020 (92%) |
| Alunos com INEP gravado | 23.903 (18%) |
| Tempo da carga / da recarga | 76 s / 64 s |

A recarga não duplicou nada e a conferência fechou sem diferença.

### Matrículas e enturmações (22/12/2026)

Com `matricula` (já carregada) e `enturmacao` das matrículas de 2025
(158.059 linhas, exportadas com
`-Filtro 'matricula_id IN (SELECT matricula_id FROM integracao.matricula WHERE ano_letivo = 2025)'`):

| Etapa | Lidas | Gravadas | Rejeitadas | Motivo das rejeições |
| --- | ---: | ---: | ---: | --- |
| `matriculas` | 162.247 | 161.715 | 532 | motivos de encerramento 14, 22, 99 e 21, à espera da SEE |
| `enturmacoes` | 158.059 | 157.764 | 295 | 293 de matrículas rejeitadas e 2 da turma sem etapa |

Carga das duas em 61 s; recarga em 56 s, sem duplicar nada. A situação por
matrícula fecha com o SIMAED:

| Situação no i-Educar | Matrículas | No SIMAED |
| --- | ---: | --- |
| em andamento (3) | 130.149 | ativas |
| transferido (4) | 17.610 | transferido 17.149 + remanejado de modalidade 461 |
| aprovado (1) | 7.279 | aprovado |
| abandono (6) | 3.057 | desistente 2.644 + desistente da alocação 298 + alvará 115 |
| reprovado (2) | 2.816 | reprovado |
| cancelada (`ativo = 0`) | 566 | matrícula cancelada (indevida) |
| reclassificado (5) | 177 | reclassificações e avanço escolar |
| falecido (15) | 61 | falecimento |

Também: 136.308 alunos com matrícula em 2025, cada um com uma única "última
matrícula"; 837 matrículas regulares ativas em dobro (410 alunos), gravadas
com o aviso `matricula_ativa_duplicada`.

**Defeitos encontrados na carga real e corrigidos:** a view `matricula` tem uma
coluna `situacao` que colidia com um apelido da consulta (o teste passou a ter
essa coluna); e a marca de última matrícula ficava numa matrícula rejeitada em
72 alunos.

### Conferência de 2025 com o Conecta (22/12/2026)

Retrato do Conecta com 147.781 matrículas de 2025 (dados até 22/12/2026),
conferido contra a cópia do SIMAED de 01/12/2025. Retrato e conferência levam
9 s cada.

| Medida | Resultado |
| --- | --- |
| Matrículas do Conecta que estão no i-Educar | 147.230 de 147.781 (99,63%) |
| Delas, com a mesma escola / o mesmo aluno / a mesma turma | 100% / 100% / 99,87% |
| Do Conecta, rejeitadas na carga (motivo pendente) | 6 |
| Só no Conecta (não estão na cópia do SIMAED) | 545, das quais 47 matriculadas depois da cópia |
| Só na cópia do SIMAED | 15.011 (14.485 carregadas e 526 rejeitadas): 7.241 da educação especial (AEE), 4.806 transferidas, 565 canceladas, 412 desistentes da chamada pública ou com vínculo a ela, e outras |

Leitura (HIPÓTESES a confirmar com o Conecta):

- o Conecta não guarda a educação especial (AEE) nem matrículas canceladas, e
  parte das transferidas, o que explica a maior parte das 15.011;
- as 498 matrículas do Conecta feitas antes da cópia, mas ausentes dela, podem
  ter sido excluídas no SIMAED depois de importadas pelo Conecta;
- nas situações, 122 mil matrículas finalizadas no Conecta (aprovado,
  reprovado, desistente, transferido) estão em andamento no i-Educar: efeito da
  data da cópia do SIMAED, anterior ao encerramento do ano. As divergências
  restantes (por exemplo, transferido no Conecta e desistente no i-Educar)
  somam 284 matrículas.
- Por escola, 141 escolas têm o mesmo número de matrículas e 442 têm mais no
  i-Educar, pelos motivos acima.

### 2024 e 2025 juntos (22/12/2026)

Exportação dos dois anos em 18 s (324.605 matrículas, 321.004 enturmações,
15.130 turmas, 170.293 alunos); carga de todas as etapas em 7 min (416 s);
conferência sem diferença.

| Etapa | Lidas | Gravadas | Rejeitadas | Motivo das rejeições |
| --- | ---: | ---: | ---: | --- |
| `escolas` | 2.115 | 591 | 1.524 | fora do recorte (6 escolas a mais com matrícula em 2024) |
| `anos_letivos` | 1.159 | 1.159 | 0 | |
| `alunos` | 170.293 | 170.293 | 0 | 165.765 alunos depois de 4.524 unificações; 1.482 avisos de CPF compartilhado, 18 de INEP |
| `turmas` | 15.130 | 15.080 | 50 | 32 sem etapa no SIMAED, 18 com período letivo sem datas (todas de 2024, menos 1) |
| `matriculas` | 324.605 | 317.751 | 6.854 | motivos à espera da SEE: em 2024, 5.502 do motivo 99, 625 do 14, 128 do 22, 65 do 21 |
| `enturmacoes` | 321.004 | 309.853 | 11.151 | 10.490 de matrículas rejeitadas, 661 de turmas rejeitadas |

**Conferência de 2024 com o Conecta** (149.239 matrículas, dados até 12/11/2026):

| Medida | Resultado |
| --- | --- |
| Matrículas do Conecta que estão no i-Educar | 149.225 (99,99%) |
| Delas, com a mesma escola / o mesmo aluno / a mesma turma | 100% / 100% / 99,55% |
| Com a mesma situação final nos dois | 149.110 (99,92%); mais 41 "alvará de soltura" no Conecta, que são "desistente" no i-Educar |
| Só no Conecta | 11 |

Em 2024 as duas cópias estão encerradas, e a comparação de situações é
direta. Das 5.502 matrículas de 2024 com o motivo 99 ("encerramento manual
autorizado pela coordenação"), 5.497 são da educação especial: HIPÓTESE, o
SIMAED usa esse motivo para fechar as matrículas do AEE no fim do ano. Isso
orienta a decisão S6 da SEE.

**Defeito encontrado e corrigido:** com dois anos, a consulta de coerência da
conferência passou de 10 minutos. A busca da última enturmação usava
`DISTINCT ON` sobre uma CTE sem estatísticas; com `LATERAL ... LIMIT 1`, que
usa o índice de `matricula_turma`, a conferência leva segundos.

### Regras de avaliação (22/12/2026)

Carga em menos de 1 s: 17 pacotes usados nas matrizes de 2024 e 2025 viraram
17 regras, sem rejeição; 54 séries e anos ligados a uma regra; conferência sem
diferença.

| Regra (pacote do SIMAED) | Etapas | Recuperações específicas | Média | Recuperação final |
| --- | --- | --- | --- | --- |
| 2º ano EF a 3ª série EM (2024 e 2025) | 4 bimestres | R1 = 1;2, R2 = 3;4, substituem a nota menor | 7 | RA, média 5 |
| Colégio Militar (2023, ainda usado em 2024) | 4 bimestres | idem | 8 | RF, média 5 |
| Segmentos EJA (2024 e 2025) | 2 notas | uma para cada nota | 7 | recuperação semestral, média 5 |
| Novo Ensino Médio | lançamento anual | — | 7 | lançamento final, média 5 (2025) |
| 1º ano, AEE e projeto de complementação | sem nota | — | — | — |
| `SIMAED - sem nota` (criada pela etapa) | sem nota | — | — | — |

- **Série e ano.** 21 séries e anos usam mais de um pacote (aviso
  `varios_pacotes`, com os pacotes e o número de componentes de cada um): ficou
  o que cobre mais componentes. Na amostra de notas de 2024 (1 aluno em cada
  20), **99,06%** das notas (283.302 de 285.978) foram lançadas no critério da
  regra escolhida para a série. As outras 2.676 são, sobretudo, de pacotes do
  ano anterior que algumas matrizes continuaram usando (1.283 do pacote de 2023
  do 2º ao 5º ano, 680 do 1º ano) e do Novo Ensino Médio (449).
- **Sem pacote.** Pré-escolar I e II (2024 e 2025) e educação especial (2024)
  têm turmas e nenhuma matriz com pacote: receberam a regra `SIMAED - sem nota`
  (aviso `sem_pacote`).
- **EJA.** As regras da EJA têm duas etapas, como o módulo "Semestre" das
  turmas semestrais: isso confirma a hipótese da carga das turmas.

**O cálculo do i-Educar não reproduz o do SIMAED.** A regra do SIMAED,
reconstruída a partir das notas de 2024 (ver levantamento do SIMAED, 3.3),
acerta 98,21% das médias finais e 99,84% das aprovações da amostra:

1. a recuperação do semestre substitui **cada** bimestre menor que ela;
2. a média do semestre é arredondada a uma casa (meio para cima), e a média
   anual `M` é a média dos dois semestres, arredondada;
3. com `M` ≥ 7, a média final é `M`; senão, (`M` + RA) / 2, com RA = 0 quando
   não foi lançada; aprova com 5.

O i-Educar não consegue expressar isso:

- a linguagem das fórmulas (`Se`, `Et`, `Rc`, `E1`…, `+ * / ( ) ? : > <`) não
  tem máximo nem arredondamento intermediário;
- a recuperação por etapas específicas substitui as notas das etapas só quando
  é maior que a **média** delas (`Boletim.php`), e não nota a nota.

As regras criadas são a aproximação mais próxima: média aritmética, fórmula de
recuperação `(Se / Et + Rc) / 2`, recuperações específicas com "substitui menor
nota", uma casa decimal e 75% de presença por componente. Por isso a etapa de
resultados vai trazer a média final e a situação **como o SIMAED gravou**, sem
recálculo pelo i-Educar; o cálculo exato fica para o diário do Acre
(`acre/diario`), que vai calcular os anos seguintes.

### Componentes da turma e matriz curricular (22/12/2026)

Extração de `turma_componente` só das turmas de 2024 e 2025 (174.595 linhas,
filtro `turma_id IN (SELECT turma_id FROM integracao.turma WHERE ano_letivo IN
(2024, 2025))`), em 2 s; carga em 32 s; conferência sem diferença.

| Medida | Resultado |
| --- | --- |
| Componentes de turma lidos / gravados / rejeitados | 174.595 / 174.278 / 317 (todos de turmas rejeitadas na etapa de turmas) |
| Linhas em `componente_curricular_turma` | 147.969, em 15.063 turmas (as multisseriadas têm o componente uma vez) |
| Matriz da série (`componente_curricular_ano_escolar`) | 544 pares componente × série |
| Matriz na escola (`escola_serie_disciplina`) | 54.139 |
| Componentes próprios criados | 143, em 6.403 turmas |
| Turmas sem componente | 17, de 2025; também não têm componente no SIMAED |

**Componente do SIMAED não é disciplina.** O componente do SIMAED é um item
da matriz, com nome próprio, ligado a uma disciplina ("área de conhecimento").
No Novo Ensino Médio, vários itens da mesma matriz caem na mesma disciplina:
só em "OUTRAS" há 33 nomes (Projeto de Vida, Eletiva, Estudo Orientado, Rotas
e Trilhas), e há trilhas em Matemática e Língua Portuguesa. Ligar o item só à
disciplina juntaria esses componentes, e as notas deles iam colidir. Por isso:

- o item com o nome da disciplina (sem acentos, maiúsculas nem pontuação) usa
  o componente da disciplina: 88% das linhas;
- o item com outro nome vira um componente próprio, pela chave "disciplina +
  nome", na área e com o código do Censo da disciplina. Nenhuma turma ficou
  com dois itens no mesmo componente;
- o AEE (413 linhas, sem disciplina) vira um componente da área padrão.

O i-Educar lista os componentes da turma pela tabela da turma
(`App_Model_IedFinder::getComponentesTurma`), com as cargas da matriz. Nomes
abreviados de itinerários ("MAT 3U1S1/2", "CHSA - 2U1S1/2") viram componentes
com esse nome: a SEE pode querer renomeá-los.

**Migration nova:** a chave do SIMAED no de-para, nas rejeições e nos avisos
passou de 60 para 255 caracteres (`2026_12_22_000004`), por causa dos nomes
longos de itinerários.

### Notas, faltas e resultados de 2024 e 2025 (23/12/2026)

Extração das views `nota`, `falta` e `resultado_componente` com o filtro
`ano_letivo IN (2024, 2025)` em 4 min (9,77 milhões de notas, 9,43 milhões de
fichas de falta, 3,26 milhões de resultados por componente); área
intermediária em 3 min; carga de `notas` em 16 min, `faltas` em 12 min e
`resultados_componente` em 4 min.

| Etapa | Lidas | Gravadas | Rejeitadas |
| --- | ---: | ---: | ---: |
| `notas` | 9.768.759 | 9.710.523 (99,4%) | 58.236 |
| `faltas` | 9.434.421 | 9.408.994 (99,7%) | 25.427 |
| `resultados_componente` | 3.263.547 | 1.710.199 | 1.553.348 |

| Etapa | Motivo da rejeição | Linhas |
| --- | --- | ---: |
| `notas` | lançamento final do 1º ano sem divisão (divisão 0): o conceito entra pelo resultado do componente | 48.213 |
| `notas` | matrícula não carregada | 7.355 |
| `notas` | nota repetida (troca de programa): ficou a mais recente | 1.382 |
| `notas` | nota sem matrícula no SIMAED | 1.281 |
| `notas` | recuperação especial, sem equivalente | 5 |
| `faltas` | matrícula não carregada | 10.491 |
| `faltas` | falta repetida: ficou a mais recente | 8.212 |
| `faltas` | falta sem matrícula no SIMAED | 6.703 |
| `faltas` | divisão desconhecida | 21 |
| `resultados_componente` | resultado parcial: matrícula ainda em andamento no SIMAED (a cópia é anterior ao encerramento de 2025) | 1.280.931 |
| `resultados_componente` | sem matrícula na etapa do programa: o aluno tem matrícula em outra etapa no ano | 246.577 |
| `resultados_componente` | resultado ainda não calculado no SIMAED | 14.915 |
| `resultados_componente` | matrícula não carregada | 5.333 |
| `resultados_componente` | sem matrícula no SIMAED | 4.715 |
| `resultados_componente` | resultado repetido: ficou o do programa mais recente | 877 |

No destino: 290.689 boletins (`nota_aluno`), 9.024.599 notas por componente e
etapa (as recuperações semestrais ficam na mesma linha do bimestre), 9.408.994
faltas por componente e etapa e 1.710.199 médias, todas bloqueadas.

**Situação por componente nas médias gravadas:**

| Ano | Aprovado | Reprovado | Reprovado por faltas | Aprovado pelo conselho | Em andamento |
| --- | ---: | ---: | ---: | ---: | ---: |
| 2024 | 1.202.014 | 221.681 | 87.038 | 384 | 519 |
| 2025 (só matrículas encerradas) | 49.530 | 117.879 | 31.130 | 11 | 13 |

Em 2025 só entram os resultados das 23.854 matrículas já encerradas na cópia:
46% transferências, 31% aprovações e 10% abandonos. O resultado do componente
de quem saiu no meio do ano é o que o SIMAED gravou na saída, por isso a
proporção de reprovações é alta.
Com uma cópia do SIMAED posterior ao encerramento, os resultados de 2025 entram
completos.

**Decisões e achados:**

- **Notas em ponto flutuante.** O SIMAED grava 1,1 como `1.1000000000000001`.
  O valor é arredondado a 4 casas, a precisão de
  `nota_componente_curricular.nota` (a primeira carga falhou porque o texto
  não cabia em `nota_arredondada`, de 10 caracteres).
- **Novo Ensino Médio.** O lançamento anual vai para a etapa 4
  (`etapa_lancamento_unico`), porque as turmas têm módulos de 4 bimestres.
- **Média bloqueada.** O i-Educar não reproduz o cálculo do SIMAED (ver "Regras
  de avaliação"): a média e a situação vão como o SIMAED gravou, com
  `bloqueada = true`.
- **Faltas abonadas.** A quantidade gravada é faltas menos abonadas (161 mil
  fichas com abono), porque o i-Educar calcula a frequência pela quantidade e
  não tem abono.
- **Sem de-para por linha.** As três etapas gravam em SQL (`INSERT ... SELECT`
  com upsert) a partir de `acre.mapa_divisao` e `acre.mapa_componente`
  (migration `2026_12_22_000005`). A conferência procura cada linha da origem
  no destino, com o mesmo valor (`ConferePorDestino`).
- **Desempenho.** Depois de inserir milhões de linhas, as estatísticas ficam
  desatualizadas e o planejador escolhe planos ruins: as etapas rodam `ANALYZE`
  no fim. Um `EXISTS` dentro de `CASE` (que o PostgreSQL não transforma em
  junção) fez a etapa de resultados levar quase 4 h; com junção, 4 min.

## Pendências

- **Conferência:** com uma cópia do SIMAED posterior ao encerramento de 2025, a
  comparação de situações fica direta. Vale filtrar o escopo do Conecta (sem
  AEE e canceladas) no relatório por escola.
- **Matrículas:**
  - as 532 matrículas dos motivos pendentes (S6) entram quando a SEE decidir;
  - as 837 matrículas ativas em dobro precisam de revisão nas escolas;
  - ainda sem dependências, dispensas, itinerário por matrícula e semestre da
    EJA;
  - o rendimento (taxas de aprovação, reprovação e abandono) só pode ser
    comparado com uma cópia do SIMAED posterior ao encerramento do ano.
- **Alunos:**
  - os responsáveis entram só como nome (`nome_mae`, `nome_pai`,
    `nome_responsavel`, `aluno.nm_mae`, `aluno.nm_pai`): as pessoas deles, o
    endereço, os contatos e as deficiências ficam para etapas próprias;
  - os 482 avisos de CPF compartilhado e os 6 de INEP precisam de revisão pela
    SEE; o INEP de 82% dos alunos virá do Educacenso;
  - falta comparar com o Conecta, junto com as matrículas.
- **Calendário por convenção** (decisão S7 do plano): as datas dos bimestres
  são divididas igualmente no período letivo. Os 92 eventos de calendário do
  SIMAED (feriados, quase todos de 2015) não foram carregados.
- **Regras de avaliação:**
  - o i-Educar não recalcula a média como o SIMAED (ver "Regras de
    avaliação"): não usar o recálculo do boletim nos anos migrados;
  - o Novo Ensino Médio tem lançamento anual, e as turmas dele, módulos de 4
    bimestres: a etapa de notas precisa decidir em qual etapa gravar o
    lançamento;
  - a recuperação especial (RE) dos pacotes antigos e a progressão parcial não
    têm equivalente nas regras criadas.
- **Notas e resultados:**
  - os resultados de 2025 esperam uma cópia do SIMAED posterior ao
    encerramento do ano;
  - os 246.577 resultados de alunos que trocaram de etapa no ano não têm
    matrícula no SIMAED; vale perguntar ao CAEd se são fichas da matrícula
    antiga, que o i-Educar não precisa;
  - o 1º ano tem regra "sem nota" e conceito em `nota_arredondada`: se a SEE
    quiser o conceito no boletim do i-Educar, a regra do 1º ano precisa virar
    conceitual, com a tabela de conceitos do SIMAED;
  - ainda sem frequência por aula (`aula`), pareceres e o resultado final da
    matrícula (`resultado_final`).
  - a conferência dessas três etapas leva cerca de 1 h 30 (cruza 22 milhões de
    linhas com o destino); a diferença é zero em todas, mas a consulta pode
    ficar mais rápida.
- **Componentes:** a carga da série e da escola é a da matriz mais usada no
  ano mais recente; componentes optativos (`grupo_optativas_id`), componente
  pai e "compõe resultado" (3.488 itens com 0) ainda não foram tratados. Os
  143 componentes próprios e os nomes abreviados de itinerários precisam de
  revisão da SEE.
- **Turmas:** ainda sem docentes, itinerário formativo e código INEP (vazio no
  SIMAED de 2022 em diante). As 545 turmas encerradas no SIMAED não têm
  equivalente direto no i-Educar.
- **Decisões da SEE:**
  - os turnos intermediários do SIMAED (8 e 9) não têm equivalente no
    i-Educar (nenhuma turma de 2025 os usa);
  - 13 motivos de encerramento sem equivalente claro (-1, 4, 7, 13, 14, 19, 20,
    21, 22, 98, 99, 103 e 104) ficam rejeitados. A etapa de matrículas vai
    precisar deles (decisão S6 do plano).
- **Zona de localização** (urbana ou rural) das escolas: a view `escola` do
  SIMAED não tem. Virá do Educacenso ou do Conecta.
- **Endereço, telefone e gestor** das escolas: dependem das etapas de endereço e
  de pessoas.
- **Carga horária** de cursos e séries fica 0 até a etapa de currículo
  (programa pedagógico).
- **Desempenho:** as etapas de domínio, rede e turmas gravam linha a linha
  (cerca de 2 minutos para tudo). As de alunos, matrículas e enturmações
  gravam em lote; as do diário também precisarão.
