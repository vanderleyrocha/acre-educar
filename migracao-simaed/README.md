# acre/migracao-simaed

Migração dos dados do SIMAED para o i-Educar. Implementa a decisão D4 do
[plano](https://github.com/vanderleyrocha/acre-planejamento) (seções 4.2 e 5):
área intermediária no PostgreSQL, de-para único de chaves, cargas idempotentes
por etapa e conferência de cada carga.

**Estado: esqueleto.** A estrutura, a extração, a área intermediária, o
executor de etapas e a conferência básica estão prontos e testados. Só a etapa
de turnos existe. As demais entram na ordem do plano.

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
- **Sem dados pessoais nas rejeições.** O campo `detalhe` guarda códigos e
  valores de domínio, nunca nome, CPF ou data de nascimento.

## Tabelas

| Tabela | Conteúdo |
| --- | --- |
| `simaed.<view>` | Cópia da view do SIMAED, em texto, recriada a cada extração |
| `acre.extracao_simaed` | Cada carga da área intermediária: view, arquivo, linhas, situação |
| `acre.carga_simaed` | Cada execução de etapa: lidas, gravadas, rejeitadas, situação |
| `acre.de_para_simaed` | Id do SIMAED → id do i-Educar, por entidade |
| `acre.carga_rejeicao` | Linhas rejeitadas, com motivo e detalhe |

## Como criar uma etapa

1. Crie uma classe em `src/Carga/Etapas` que implemente `Etapa`.
2. Em `executar()`, chame `Staging::exigir()`, leia `simaed.<view>` e, para cada
   linha, chame `$carga->lida()` e depois `$carga->gravar()` ou
   `$carga->rejeitar()`.
3. Use o de-para (`DeParaSimaed::buscar()`) para achar registros já carregados
   e as chaves estrangeiras de etapas anteriores.
4. Acrescente a classe em `migracao-simaed.etapas`, na posição certa da ordem.
5. Escreva o teste com uma extração falsa, como em
   `tests/Feature/CargaTurnosTest.php`.

## Próximas etapas (ordem do plano)

| Ordem | Etapas |
| --- | --- |
| 0 Domínios | motivos de encerramento, conceitos, pacotes e divisões de avaliação, etapas, disciplinas, itinerários |
| 1 Rede | instituições (SEE, núcleos), escolas, espaços, etapas por escola |
| 2 Calendário | períodos letivos, eventos |
| 3 Currículo | programas pedagógicos e componentes |
| 4 Pessoas | alunos (depois da unificação), responsáveis, necessidades, servidores |
| 5 Turmas | turmas, etapas, componentes, docentes |
| 6 Matrículas | matrículas, enturmações, dependências, dispensas, chave de notas |
| 7 a 9 | diário, resultados, históricos |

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

## Pendências

- Os turnos intermediários do SIMAED (8 e 9) não têm equivalente no i-Educar e
  ficam rejeitados até a SEE decidir o destino.
