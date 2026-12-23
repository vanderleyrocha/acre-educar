<?php

namespace Acre\MigracaoSimaed\Carga\Etapas;

use Acre\MigracaoSimaed\Carga\Auditoria;
use Acre\MigracaoSimaed\Carga\Carga;
use Acre\MigracaoSimaed\Carga\Contexto;
use Acre\MigracaoSimaed\Carga\EtapaSimaed;
use Acre\MigracaoSimaed\Carga\Pessoas\Identidade;
use Acre\MigracaoSimaed\Carga\Pessoas\UnificacaoDeAlunos;
use Acre\MigracaoSimaed\Staging\Staging;
use Illuminate\Support\Facades\DB;

/**
 * Alunos (views integracao.aluno e aluno_responsavel) => cadastro.pessoa,
 * cadastro.fisica, cadastro.documento, cadastro.fisica_raca, pmieducar.aluno
 * e modules.educacenso_cod_aluno.
 *
 * - Recorte: os alunos exportados (o script de extração filtra pelos alunos
 *   das matrículas dos anos carregados).
 * - Unificação: UnificacaoDeAlunos decide quais cadastros são a mesma pessoa.
 *   Todos os códigos do grupo apontam para o mesmo aluno no de-para, e os
 *   dados vêm do principal, completados pelos demais. Cada unificação e cada
 *   CPF ou INEP descartado viram um aviso em acre.carga_aviso.
 * - O RA do SIMAED (o código do aluno, o mesmo do Conecta) vai para
 *   pmieducar.aluno.aluno_estado_id.
 * - Gravação em lote, com os ids reservados nas sequências do banco, e com
 *   a auditoria do núcleo suspensa (Auditoria).
 *
 * Os nomes de mãe, pai e responsável vão para os campos de texto do cadastro
 * (fisica.nome_mae, aluno.nm_mae etc.). As pessoas dos responsáveis, o
 * endereço, os contatos e as deficiências ficam para etapas próprias.
 */
final class Alunos extends EtapaSimaed
{
    private const array TABELAS = [
        'cadastro.pessoa',
        'cadastro.fisica',
        'cadastro.documento',
        'cadastro.fisica_raca',
        'pmieducar.aluno',
        'modules.educacenso_cod_aluno',
    ];

    private const array ZONAS = ['URBANA' => 1, 'RURAL' => 2];

    public function nome(): string
    {
        return 'alunos';
    }

    public function entidade(): string
    {
        return 'aluno';
    }

    public function view(): string
    {
        return 'aluno';
    }

    public function executar(Carga $carga): void
    {
        Staging::exigir($this->view());
        Staging::exigir('aluno_responsavel');

        Contexto::memoria();

        $usuario = Contexto::usuario();
        $linhas = $this->ler();
        $carga->lida(count($linhas));

        $validos = [];

        foreach ($linhas as $id => $linha) {
            if (self::texto($linha->nome) === null || self::texto($linha->data_nascimento) === null) {
                $carga->rejeitar($this->entidade(), $id, 'Aluno sem nome ou sem data de nascimento.');

                continue;
            }

            $validos[$id] = $linha;
        }

        // Gerador: evita uma segunda cópia de todos os alunos na memória.
        $unificacao = new UnificacaoDeAlunos((function () use ($validos) {
            foreach ($validos as $linha) {
                yield [
                    'id' => (string) $linha->aluno_id,
                    'nome' => $linha->nome,
                    'nascimento' => $linha->data_nascimento,
                    'inep' => self::texto($linha->codigo_inep),
                    'cpf' => $linha->cpf,
                    'mae' => $linha->mae,
                    'cpfs_filiacao' => array_values(array_filter([Identidade::cpf($linha->mae_cpf), Identidade::cpf($linha->pai_cpf)])),
                ];
            }
        })());

        Auditoria::suspensa(self::TABELAS, fn () => $this->gravar($carga, $validos, $unificacao, $usuario));

        foreach ($unificacao->avisos() as $id => $avisos) {
            foreach ($avisos as $aviso) {
                $carga->avisar($this->entidade(), $id, $aviso['tipo'], $aviso['motivo'], $aviso['detalhe']);
            }
        }
    }

    /**
     * Alunos com os nomes e CPFs da filiação, numa consulta só.
     *
     * @return array<string, object>
     */
    private function ler(): array
    {
        $linhas = DB::select(<<<'SQL'
            WITH r AS (
                SELECT aluno_id,
                       max(nome) FILTER (WHERE papel = 'FILIACAO 1') AS mae,
                       max(cpf) FILTER (WHERE papel = 'FILIACAO 1') AS mae_cpf,
                       max(nome) FILTER (WHERE papel = 'FILIACAO 2') AS pai,
                       max(cpf) FILTER (WHERE papel = 'FILIACAO 2') AS pai_cpf,
                       max(nome) FILTER (WHERE papel = 'RESPONSAVEL') AS responsavel
                  FROM simaed.aluno_responsavel
                 GROUP BY aluno_id
            )
            SELECT a.aluno_id, a.codigo_inep, a.nome, a.nome_social, a.data_nascimento, a.sexo, a.cor_codigo,
                   a.povo_indigena, a.nacionalidade_codigo, a.municipio_nascimento_ibge, a.cpf, a.nis,
                   a.cartao_sus, a.rg, a.zona_residencial,
                   r.mae, r.mae_cpf, r.pai, r.pai_cpf, r.responsavel
              FROM simaed.aluno a
              LEFT JOIN r ON r.aluno_id = a.aluno_id
             ORDER BY a.aluno_id::bigint
        SQL);

        $porId = [];

        foreach ($linhas as $linha) {
            $porId[(string) $linha->aluno_id] = $linha;
        }

        return $porId;
    }

    /**
     * @param  array<string, object>  $linhas
     */
    private function gravar(Carga $carga, array $linhas, UnificacaoDeAlunos $unificacao, int $usuario): void
    {
        $grupos = $unificacao->grupos();
        $dePara = $carga->dePara()->mapa($this->entidade());
        $cidades = DB::table('public.cities')->whereNotNull('ibge_code')->pluck('id', 'ibge_code')->all();
        $povos = DB::table('modules.povo_indigena_educacenso')->pluck('id', 'name')
            ->mapWithKeys(fn ($id, $nome) => [Identidade::nome($nome) => (int) $id])->all();
        $racas = DB::table('cadastro.raca')->whereNotNull('raca_educacenso')->pluck('cod_raca', 'raca_educacenso')->all();

        // Aluno já carregado: reaproveita o cod_aluno e a pessoa.
        $existentes = [];
        foreach ($grupos as $principal => $ids) {
            foreach ($ids as $id) {
                if (isset($dePara[$id])) {
                    $existentes[$principal] = $dePara[$id];

                    break;
                }
            }
        }

        // Junção com o de-para, e não whereIn: são até centenas de milhares de
        // códigos, acima do limite de parâmetros do PostgreSQL (65.535).
        $pessoasExistentes = DB::table('pmieducar.aluno as a')
            ->join('acre.de_para_simaed as d', fn ($join) => $join->on('d.id_ieducar', '=', 'a.cod_aluno')->where('d.entidade', '=', $this->entidade()))
            ->distinct()
            ->pluck('a.ref_idpes', 'a.cod_aluno')
            ->all();
        $novos = array_values(array_diff(array_keys($grupos), array_keys($existentes)));
        $novasPessoas = self::reservar('cadastro.seq_pessoa', count($novos));
        $novosAlunos = self::reservar('pmieducar.aluno_cod_aluno_seq', count($novos));

        $ids = [];
        foreach ($novos as $i => $principal) {
            $ids[$principal] = ['pessoa' => $novasPessoas[$i], 'aluno' => $novosAlunos[$i]];
        }
        foreach ($existentes as $principal => $codAluno) {
            $ids[$principal] = ['pessoa' => (int) $pessoasExistentes[$codAluno], 'aluno' => $codAluno];
        }

        $agora = now();
        $tabelas = ['pessoa' => [], 'fisica' => [], 'documento' => [], 'raca' => [], 'aluno' => [], 'inep' => []];
        $mapa = [];

        foreach ($grupos as $principal => $membros) {
            // O PHP guarda chaves numéricas como inteiros: o código volta a texto.
            $principal = (string) $principal;
            ['pessoa' => $idpes, 'aluno' => $codAluno] = $ids[$principal];
            $valor = fn (string $campo) => self::primeiro(array_map(fn ($id) => $linhas[$id]->{$campo}, $membros));
            $chave = fn (string $campo) => self::primeiro(array_map(fn ($id) => $unificacao->chaves($id)[$campo], $membros));

            $nome = self::texto($linhas[$principal]->nome, 150);
            $mae = self::texto($valor('mae'), 150);
            $pai = self::texto($valor('pai'), 150);
            $inep = $chave('inep');
            $cor = self::inteiro($valor('cor_codigo'));

            $tabelas['pessoa'][] = [
                'idpes' => $idpes, 'nome' => $nome, 'tipo' => 'F', 'situacao' => 'A',
                'origem_gravacao' => 'M', 'operacao' => 'I', 'data_cad' => $agora,
            ];

            $tabelas['fisica'][] = [
                'idpes' => $idpes,
                'data_nasc' => $linhas[$principal]->data_nascimento,
                'sexo' => in_array($valor('sexo'), ['M', 'F'], true) ? $valor('sexo') : null,
                'nacionalidade' => in_array(self::inteiro($valor('nacionalidade_codigo')), [1, 2, 3], true) ? self::inteiro($valor('nacionalidade_codigo')) : null,
                'idmun_nascimento' => $cidades[self::inteiro($valor('municipio_nascimento_ibge')) ?? 0] ?? null,
                'cpf' => $chave('cpf'),
                'nis_pis_pasep' => self::digitos($valor('nis'), 11),
                'sus' => self::digitos($valor('cartao_sus'), 15),
                'nome_social' => self::texto($valor('nome_social'), 150),
                'zona_localizacao_censo' => self::ZONAS[$valor('zona_residencial')] ?? null,
                'povo_indigena_educacenso_id' => $povos[Identidade::nome($valor('povo_indigena')) ?? ''] ?? null,
                'nome_mae' => $mae,
                'nome_pai' => $pai,
                'nome_responsavel' => self::texto($valor('responsavel'), 150),
                'idpes_cad' => null,
                'origem_gravacao' => 'M',
                'operacao' => 'I',
                'data_cad' => $agora,
                'ativo' => 1,
            ];

            if (($rg = self::texto($valor('rg'), 25)) !== null) {
                $tabelas['documento'][] = ['idpes' => $idpes, 'rg' => $rg, 'origem_gravacao' => 'M', 'operacao' => 'I', 'data_cad' => $agora];
            }

            if ($cor !== null && isset($racas[$cor])) {
                $tabelas['raca'][] = ['ref_idpes' => $idpes, 'ref_cod_raca' => (int) $racas[$cor]];
            }

            $tabelas['aluno'][] = [
                'cod_aluno' => $codAluno,
                'ref_idpes' => $idpes,
                'ref_usuario_cad' => $usuario,
                'data_cadastro' => $agora,
                'ativo' => 1,
                'aluno_estado_id' => (string) $principal,
                'nm_mae' => $mae,
                'nm_pai' => $pai,
                'updated_at' => $agora,
            ];

            if ($inep !== null && ctype_digit($inep)) {
                $tabelas['inep'][] = [
                    'cod_aluno' => $codAluno, 'cod_aluno_inep' => (int) $inep, 'nome_inep' => $nome,
                    'fonte' => 'simaed', 'created_at' => $agora, 'updated_at' => $agora,
                ];
            }

            foreach ($membros as $id) {
                $mapa[$id] = $codAluno;

                if ($id !== $principal) {
                    $carga->avisar($this->entidade(), $id, 'unificado', 'Cadastro unificado com outro do SIMAED (mesmo nome e nascimento, e mesmo INEP, CPF ou mãe).', [
                        'principal' => $principal,
                    ]);
                }
            }

            // Grava em blocos para não acumular todas as linhas na memória.
            if (count($tabelas['aluno']) >= (int) config('migracao-simaed.tamanho_lote_gravacao', 1000)) {
                $this->descarregar($tabelas);
                $tabelas = ['pessoa' => [], 'fisica' => [], 'documento' => [], 'raca' => [], 'aluno' => [], 'inep' => []];
            }
        }

        $this->descarregar($tabelas);
        $carga->gravarLote($this->entidade(), $mapa);
    }

    /**
     * Grava um bloco nas seis tabelas, na ordem das chaves estrangeiras.
     *
     * @param  array<string, list<array<string, mixed>>>  $tabelas
     */
    private function descarregar(array $tabelas): void
    {
        $this->upsert('cadastro.pessoa', $tabelas['pessoa'], ['idpes'], ['nome', 'tipo', 'situacao']);
        $this->upsert('cadastro.fisica', $tabelas['fisica'], ['idpes'], [
            'data_nasc', 'sexo', 'nacionalidade', 'idmun_nascimento', 'cpf', 'nis_pis_pasep', 'sus', 'nome_social',
            'zona_localizacao_censo', 'povo_indigena_educacenso_id', 'nome_mae', 'nome_pai', 'nome_responsavel', 'ativo',
        ]);
        $this->upsert('cadastro.documento', $tabelas['documento'], ['idpes'], ['rg']);
        $this->upsert('cadastro.fisica_raca', $tabelas['raca'], ['ref_idpes'], ['ref_cod_raca']);
        $this->upsert('pmieducar.aluno', $tabelas['aluno'], ['cod_aluno'], ['ref_idpes', 'ativo', 'aluno_estado_id', 'nm_mae', 'nm_pai', 'updated_at']);
        $this->upsert('modules.educacenso_cod_aluno', $tabelas['inep'], ['cod_aluno', 'cod_aluno_inep'], ['nome_inep', 'updated_at']);
    }

    /**
     * @param  list<array<string, mixed>>  $linhas
     * @param  list<string>  $chave
     * @param  list<string>  $atualizar
     */
    private function upsert(string $tabela, array $linhas, array $chave, array $atualizar): void
    {
        foreach (array_chunk($linhas, (int) config('migracao-simaed.tamanho_lote_gravacao', 1000)) as $lote) {
            DB::table($tabela)->upsert($lote, $chave, $atualizar);
        }
    }

    /**
     * Reserva n valores da sequência de uma vez.
     *
     * @return list<int>
     */
    private static function reservar(string $sequencia, int $quantidade): array
    {
        if ($quantidade === 0) {
            return [];
        }

        return array_map(
            fn ($linha) => (int) $linha->id,
            DB::select('SELECT nextval(?::regclass) AS id FROM generate_series(1, ?)', [$sequencia, $quantidade])
        );
    }

    /**
     * Primeiro valor não vazio.
     *
     * @param  list<string|null>  $valores
     */
    private static function primeiro(array $valores): ?string
    {
        foreach ($valores as $valor) {
            if ($valor !== null && trim($valor) !== '') {
                return trim($valor);
            }
        }

        return null;
    }

    /**
     * Só dígitos e com até $tamanho dígitos; senão, nulo.
     */
    private static function digitos(?string $valor, int $tamanho): ?string
    {
        $valor = preg_replace('/\D/', '', (string) $valor);

        return $valor === '' || strlen($valor) > $tamanho ? null : $valor;
    }
}
