<?php

namespace Acre\MigracaoSimaed\Carga\Etapas;

use Acre\MigracaoSimaed\Carga\Carga;
use Acre\MigracaoSimaed\Carga\Contexto;
use Acre\MigracaoSimaed\Carga\EtapaSimaed;
use Acre\MigracaoSimaed\Staging\Staging;
use Illuminate\Support\Facades\DB;

/**
 * Etapas de ensino (view integracao.etapa) => tipos de ensino, níveis,
 * cursos e séries do i-Educar.
 *
 * - tipo de ensino do SIMAED => pmieducar.tipo_ensino (reaproveita pelo nome);
 * - nível do SIMAED => pmieducar.nivel_ensino (pelo nome) e pmieducar.curso;
 * - etapa do SIMAED => pmieducar.serie, na ordem da etapa dentro do nível.
 *
 * A carga horária fica 0: ela vem da matriz curricular (programa pedagógico),
 * na etapa de currículo. A sequência entre séries (etapa anterior) também
 * fica para depois.
 */
final class EtapasDeEnsino extends EtapaSimaed
{
    private const int ENSINO_REGULAR = 1;

    public function nome(): string
    {
        return 'etapas_ensino';
    }

    public function entidade(): string
    {
        return 'etapa';
    }

    public function view(): string
    {
        return 'etapa';
    }

    public function executar(Carga $carga): void
    {
        Staging::exigir($this->view());

        $instituicao = Contexto::instituicao();
        $usuario = Contexto::usuario();
        $dePara = $carga->dePara();

        $linhas = $this->origem()->orderByRaw('nivel_id::int, ordem::int, etapa_id::int')->get();

        foreach ($linhas->groupBy('nivel_id') as $nivelId => $etapas) {
            $primeira = $etapas->first();
            $tipoEnsinoId = self::inteiro($primeira->tipo_ensino_id);
            $nivelNome = self::texto($primeira->nivel) ?? "Nível {$nivelId}";
            $tipoNome = self::texto($primeira->tipo_ensino) ?? "Tipo de ensino {$tipoEnsinoId}";

            $tipoEnsino = $this->porNome('pmieducar.tipo_ensino', 'cod_tipo_ensino', 'nm_tipo', $tipoNome, $instituicao, $usuario, [
                'atividade_complementar' => $tipoEnsinoId === 4,
            ]);
            $carga->relacionar('tipo_ensino', $tipoEnsinoId ?? 0, $tipoEnsino);

            $nivelEnsino = $this->porNome('pmieducar.nivel_ensino', 'cod_nivel_ensino', 'nm_nivel', $nivelNome, $instituicao, $usuario);
            $carga->relacionar('nivel_ensino', $nivelId, $nivelEnsino);

            $modalidade = config("migracao-simaed.modalidade_por_nivel.{$nivelId}")
                ?? config("migracao-simaed.modalidade_por_tipo_ensino.{$tipoEnsinoId}")
                ?? 1;

            // Fora do ensino regular, o nível sozinho se repete entre programas
            // (por exemplo, "ENSINO FUNDAMENTAL - ANOS FINAIS" no PCEC e no PAC).
            $nomeCurso = $tipoEnsinoId === self::ENSINO_REGULAR ? $nivelNome : "{$tipoNome} - {$nivelNome}";

            $curso = [
                'nm_curso' => mb_substr($nomeCurso, 0, 255),
                'descricao' => mb_substr("{$tipoNome} - {$nivelNome}", 0, 50),
                'sgl_curso' => mb_substr($nivelNome, 0, 15),
                'qtd_etapas' => $etapas->count(),
                'ref_cod_nivel_ensino' => $nivelEnsino,
                'ref_cod_tipo_ensino' => $tipoEnsino,
                'modalidade_curso' => $modalidade,
                'ativo' => 1,
            ];

            $cursoId = $dePara->buscar('curso', $nivelId);

            if ($cursoId === null) {
                $cursoId = (int) DB::table('pmieducar.curso')->insertGetId($curso + [
                    'ref_cod_instituicao' => $instituicao,
                    'ref_usuario_cad' => $usuario,
                    'carga_horaria' => 0,
                    'padrao_ano_escolar' => 1,
                    'multi_seriado' => 0,
                    'data_cadastro' => now(),
                ], 'cod_curso');
            } else {
                DB::table('pmieducar.curso')->where('cod_curso', $cursoId)->update($curso);
            }

            $carga->relacionar('curso', $nivelId, $cursoId);

            foreach ($etapas->values() as $posicao => $linha) {
                $carga->lida();
                $carga->gravar($this->entidade(), (int) $linha->etapa_id, $this->serie($linha, $posicao + 1, $cursoId, $usuario, $dePara->buscar($this->entidade(), (int) $linha->etapa_id)));
            }
        }
    }

    private function serie(object $linha, int $posicao, int $cursoId, int $usuario, ?int $existente): int
    {
        $serie = [
            'nm_serie' => self::texto($linha->nome, 255) ?? "Etapa {$linha->etapa_id}",
            'ref_cod_curso' => $cursoId,
            'etapa_curso' => $posicao,
            // A tela do i-Educar só conhece 1 (não) e 2 (sim).
            'concluinte' => self::inteiro($linha->ultima_etapa) === 1 ? 2 : 1,
            'idade_inicial' => self::inteiro($linha->idade_minima),
            'idade_final' => self::inteiro($linha->idade_maxima),
            'etapa_educacenso' => self::inteiro($linha->etapa_censo_codigo),
            'ativo' => 1,
        ];

        if ($existente !== null) {
            DB::table('pmieducar.serie')->where('cod_serie', $existente)->update($serie);

            return $existente;
        }

        return (int) DB::table('pmieducar.serie')->insertGetId($serie + [
            'ref_usuario_cad' => $usuario,
            'carga_horaria' => 0,
            'data_cadastro' => now(),
        ], 'cod_serie');
    }

    /**
     * Acha pelo nome (sem diferenciar maiúsculas) ou cria.
     *
     * @param  array<string, mixed>  $extras
     */
    private function porNome(string $tabela, string $chave, string $coluna, string $nome, int $instituicao, int $usuario, array $extras = []): int
    {
        $existente = DB::table($tabela)
            ->where('ref_cod_instituicao', $instituicao)
            ->where('ativo', 1)
            ->whereRaw("lower({$coluna}) = lower(?)", [$nome])
            ->value($chave);

        if ($existente !== null) {
            return (int) $existente;
        }

        return (int) DB::table($tabela)->insertGetId([
            $coluna => $nome,
            'ref_cod_instituicao' => $instituicao,
            'ref_usuario_cad' => $usuario,
            'data_cadastro' => now(),
            'ativo' => 1,
        ] + $extras, $chave);
    }
}
