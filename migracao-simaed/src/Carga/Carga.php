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

    public function lida(): void
    {
        $this->lidas++;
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
