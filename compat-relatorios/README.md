# acre/compat-relatorios

Pacote provisório que recria no banco 11 funções do schema `relatorio`. O
i-Educar 2.12 removeu essas funções, mas o
[pacote de relatórios](https://github.com/portabilis/i-educar-reports-package)
ainda as usa no ramo público mais novo, o `2.11`.

## Por que existe

A migration do núcleo `2026_03_10_181959_remove_relatorio_functions` apaga 15
funções do schema `relatorio`. O pacote de relatórios 2.11 usa 11 delas:

- na view `relatorio.view_historico_eja`, criada pela migration
  `2022_11_06_192000_add_report_view_historic_eja`, que falha sem
  `relatorio.prioridade_historico`;
- nas consultas de boletim, histórico, declarações, ficha do aluno e mapas
  finais, que falhariam ao gerar o relatório.

| Função | Usada em (pacote de relatórios) |
| --- | --- |
| `get_mae_aluno(integer)` | histórico, mapa final, declarações, ficha do aluno |
| `get_pai_aluno(integer)` | histórico, mapa final, declarações, ficha do aluno |
| `get_max_sequencial_matricula(integer)` | histórico de transferidos, distribuição de uniforme |
| `get_media_geral_turma(integer, integer)` | boletim |
| `get_media_turma(integer, integer, integer)` | boletim |
| `get_total_falta_componente(integer, integer)` | boletim |
| `get_total_geral_falta_componente(integer)` | boletim |
| `get_nacionalidade(numeric)` | histórico de 9 anos, ficha do aluno |
| `get_nota_exame(integer, integer)` | boletim do professor |
| `get_qtde_alunos(integer, integer)` | relatório de movimentação |
| `prioridade_historico(numeric)` | view `view_historico_eja`, históricos |

As outras 4 funções removidas pelo núcleo (`get_ddd_escola`,
`get_telefone_escola`, `get_situacao_historico` e
`get_situacao_historico_abreviado`) não são usadas pelo pacote de relatórios e
não foram recriadas. As duas primeiras dependem de `pmieducar.escola_complemento`,
que também não existe mais.

A mesma view usa a extensão `hstore` no schema `relatorio`, que o núcleo deixou
de criar em 02/06/2026 (commit `b33cbca58`, em
`database/migrations/legacy/2020_01_01_000001_create_extensions.php`). A
migration deste pacote cria a extensão com `CREATE EXTENSION IF NOT EXISTS`. A
`hstore` é uma extensão confiável (*trusted*) do PostgreSQL: o dono do banco pode
criá-la sem ser superusuário. O `down()` não a remove.

## Origem do código

O SQL de cada função, em `database/sqls/`, é a última versão do arquivo
`database/sqls/functions/relatorio.<função>.sql` do
[i-Educar](https://github.com/portabilis/i-educar) antes do commit que o
removeu. O commit está anotado no cabeçalho de cada arquivo. Licença
GPL-2.0-or-later, a mesma do i-Educar.

## Instalação

O pacote é carregado pelo `composer plug-and-play`, como os demais de
`packages/acre`. A migration tem a data `2022_11_06_000000` para rodar antes da
view do pacote de relatórios.

**Ordem em banco novo.** Num banco vazio, instale primeiro o núcleo e só depois
habilite o pacote de relatórios e este. Se tudo rodar junto num banco vazio, a
migration do núcleo `2026_03_10_181959` tenta apagar `prioridade_historico`
depois que a view `view_historico_eja` já depende dela, e falha.

## Quando remover

Assim que o pacote de relatórios ganhar um ramo compatível com o i-Educar 2.12
(sem essas funções), este pacote deixa de ser necessário. Para remover, rode
`php artisan migrate:rollback` da migration deste pacote somente depois de
atualizar o pacote de relatórios.
