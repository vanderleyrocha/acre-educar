<?php

namespace Acre\MigracaoSimaed\Carga;

use Illuminate\Support\Facades\DB;

/**
 * Uma execução de etapa: conta as linhas e registra de-para e rejeições.
 */
final class Carga
{
    private int $lidas = 0;

    private int $gravadas = 0;

    private int $rejeitadas = 0;

    public function __construct(
        public readonly int $id,
        public readonly string $etapa,
        private readonly DeParaSimaed $dePara,
    ) {}

    public function lida(int $quantidade = 1): void
    {
        $this->lidas += $quantidade;
    }

    /**
     * Registra a gravação de muitas linhas de uma vez.
     *
     * @param  array<string|int, int>  $mapa  id do SIMAED => id do i-Educar
     */
    public function gravarLote(string $entidade, array $mapa): void
    {
        $this->dePara->registrarLote($entidade, $mapa, $this->id);
        $this->gravadas += count($mapa);
    }

    /**
     * Linha gravada, mas que merece revisão (por exemplo, cadastro unificado
     * ou CPF descartado). Não altera os contadores.
     *
     * @param  array<string, mixed>  $detalhe  sem dados pessoais: códigos e valores de domínio
     */
    public function avisar(string $entidade, string|int $idSimaed, string $tipo, string $motivo, array $detalhe = []): void
    {
        DB::table('acre.carga_aviso')->insert([
            'carga_id' => $this->id,
            'entidade' => $entidade,
            'id_simaed' => (string) $idSimaed,
            'tipo' => $tipo,
            'motivo' => $motivo,
            'detalhe' => $detalhe === [] ? null : json_encode($detalhe, JSON_UNESCAPED_UNICODE),
            'criado_em' => now(),
        ]);
    }

    public function gravar(string $entidade, string|int $idSimaed, int $idIeducar): void
    {
        $this->dePara->registrar($entidade, $idSimaed, $idIeducar, $this->id);
        $this->gravadas++;
    }

    /**
     * Registra um de-para auxiliar, que não é a entidade principal da etapa
     * (por exemplo, o curso criado a partir de um nível). Não conta como
     * linha gravada.
     */
    public function relacionar(string $entidade, string|int $idSimaed, int $idIeducar): void
    {
        $this->dePara->registrar($entidade, $idSimaed, $idIeducar, $this->id);
    }

    /**
     * Conta linhas gravadas em SQL, sem de-para (etapas ConferePorDestino).
     */
    public function registrarGravadas(int $quantidade): void
    {
        $this->gravadas += $quantidade;
    }

    /**
     * Conta rejeições inseridas em acre.carga_rejeicao diretamente em SQL.
     */
    public function registrarRejeicoes(int $quantidade): void
    {
        $this->rejeitadas += $quantidade;
    }

    public function dePara(): DeParaSimaed
    {
        return $this->dePara;
    }

    /**
     * @param  array<string, mixed>  $detalhe  sem dados pessoais: códigos e valores de domínio
     */
    public function rejeitar(string $entidade, string|int $idSimaed, string $motivo, array $detalhe = []): void
    {
        DB::table('acre.carga_rejeicao')->insert([
            'carga_id' => $this->id,
            'entidade' => $entidade,
            'id_simaed' => (string) $idSimaed,
            'motivo' => $motivo,
            'detalhe' => $detalhe === [] ? null : json_encode($detalhe, JSON_UNESCAPED_UNICODE),
            'criado_em' => now(),
        ]);

        $this->rejeitadas++;
    }

    /**
     * @return array{lidas: int, gravadas: int, rejeitadas: int}
     */
    public function contadores(): array
    {
        return [
            'lidas' => $this->lidas,
            'gravadas' => $this->gravadas,
            'rejeitadas' => $this->rejeitadas,
        ];
    }
}
