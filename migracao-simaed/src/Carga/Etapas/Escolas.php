<?php

namespace Acre\MigracaoSimaed\Carga\Etapas;

use Acre\MigracaoSimaed\Carga\Carga;
use Acre\MigracaoSimaed\Carga\Contexto;
use Acre\MigracaoSimaed\Carga\EtapaSimaed;
use Acre\MigracaoSimaed\Staging\Staging;
use Illuminate\Support\Facades\DB;

/**
 * Escolas (view integracao.escola) => cadastro.pessoa, cadastro.juridica,
 * pmieducar.escola e modules.educacenso_cod_escola.
 *
 * Recorte: escolas em atividade e escolas com matrícula nos anos carregados
 * em simaed.matricula. As demais (extintas ou paralisadas, sem matrícula) são
 * rejeitadas com motivo e entram quando os anos delas forem carregados.
 *
 * Escolas do SIMAED com o mesmo código INEP viram uma escola só no i-Educar:
 * os dois códigos do SIMAED apontam para ela no de-para. A em atividade é
 * carregada primeiro e define os dados.
 *
 * Ainda não carrega endereço, telefone nem gestor: dependem das etapas de
 * endereço e de pessoas.
 */
final class Escolas extends EtapaSimaed
{
    private const int ESTADUAL = 2;

    private const array LOCALIZACOES_DIFERENCIADAS = [1, 2, 3, 7, 8];

    public function nome(): string
    {
        return 'escolas';
    }

    public function entidade(): string
    {
        return 'escola';
    }

    public function view(): string
    {
        return 'escola';
    }

    public function executar(Carga $carga): void
    {
        Staging::exigir($this->view());
        Staging::exigir('instituicao');

        $instituicao = Contexto::instituicao();
        $usuario = Contexto::usuario();

        $superiores = DB::table('simaed.instituicao')->pluck('instituicao_superior_id', 'instituicao_id');
        $regionais = $carga->dePara()->mapa('regional');
        $comMatricula = Staging::existe('matricula')
            ? DB::table('simaed.matricula')->distinct()->pluck('escola_id')->flip()
            : collect();

        $linhas = $this->origem()
            ->orderByRaw("(situacao_codigo = '1') desc, escola_id::int")
            ->get();

        foreach ($linhas as $linha) {
            $carga->lida();

            $id = (int) $linha->escola_id;
            $situacao = self::inteiro($linha->situacao_codigo);

            if ($situacao !== 1 && !$comMatricula->has($linha->escola_id)) {
                $carga->rejeitar($this->entidade(), $id, 'Fora do recorte: escola sem atividade e sem matrícula nos anos carregados.', [
                    'situacao' => $situacao,
                ]);

                continue;
            }

            $superior = $superiores[$linha->escola_id] ?? null;
            $regional = $superior === null ? null : ($regionais[$superior] ?? null);
            $inep = self::inteiro($linha->codigo_inep);

            $escola = $carga->dePara()->buscar($this->entidade(), $id)
                ?? ($inep === null ? null : $this->escolaPorInep($inep));

            $dados = [
                'situacao_funcionamento' => $situacao,
                'dependencia_administrativa' => self::ESTADUAL,
                'latitude' => self::texto($linha->latitude, 20),
                'longitude' => self::texto($linha->longitude, 20),
                'localizacao_diferenciada' => in_array(self::inteiro($linha->localizacao_diferenciada_codigo), self::LOCALIZACOES_DIFERENCIADAS, true)
                    ? self::inteiro($linha->localizacao_diferenciada_codigo)
                    : null,
                'educacao_indigena' => self::inteiro($linha->educacao_indigena),
                'regional_type_id' => $regional,
                'ativo' => 1,
            ];

            $nome = self::texto($linha->nome, 150) ?? "Escola {$id}";

            if ($escola === null) {
                $escola = $this->criar($nome, self::texto($linha->email, 255), $inep, $id, $dados, $instituicao, $usuario);
            } elseif ($carga->dePara()->buscar($this->entidade(), $id) !== null || $situacao === 1) {
                // Só atualiza com dados da própria escola ou da em atividade:
                // um código repetido de escola extinta não sobrescreve a ativa.
                $this->atualizar($escola, $nome, $dados);
            }

            $carga->gravar($this->entidade(), $id, $escola);
        }
    }

    private function escolaPorInep(int $inep): ?int
    {
        $escola = DB::table('modules.educacenso_cod_escola')->where('cod_escola_inep', $inep)->value('cod_escola');

        return $escola === null ? null : (int) $escola;
    }

    /**
     * @param  array<string, mixed>  $dados
     */
    private function criar(string $nome, ?string $email, ?int $inep, int $idSimaed, array $dados, int $instituicao, int $usuario): int
    {
        $pessoa = (int) DB::table('cadastro.pessoa')->insertGetId([
            'nome' => $nome,
            'tipo' => 'J',
            'situacao' => 'A',
            'origem_gravacao' => 'M',
            'operacao' => 'I',
            'email' => $email,
            'data_cad' => now(),
        ], 'idpes');

        DB::table('cadastro.juridica')->insert([
            'idpes' => $pessoa,
            'fantasia' => $nome,
            'origem_gravacao' => 'M',
            'operacao' => 'I',
            'idpes_cad' => $usuario,
            'data_cad' => now(),
        ]);

        $escola = (int) DB::table('pmieducar.escola')->insertGetId($dados + [
            'ref_idpes' => $pessoa,
            'ref_cod_instituicao' => $instituicao,
            'ref_usuario_cad' => $usuario,
            'sigla' => $inep === null ? "SIMAED{$idSimaed}" : (string) $inep,
            'data_cadastro' => now(),
        ], 'cod_escola');

        if ($inep !== null) {
            DB::table('modules.educacenso_cod_escola')->insert([
                'cod_escola' => $escola,
                'cod_escola_inep' => $inep,
                'nome_inep' => $nome,
                'fonte' => 'simaed',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $escola;
    }

    /**
     * @param  array<string, mixed>  $dados
     */
    private function atualizar(int $escola, string $nome, array $dados): void
    {
        DB::table('pmieducar.escola')->where('cod_escola', $escola)->update($dados + ['updated_at' => now()]);

        $pessoa = DB::table('pmieducar.escola')->where('cod_escola', $escola)->value('ref_idpes');

        if ($pessoa !== null) {
            DB::table('cadastro.pessoa')->where('idpes', $pessoa)->update(['nome' => $nome]);
            DB::table('cadastro.juridica')->where('idpes', $pessoa)->update(['fantasia' => $nome]);
        }
    }
}
