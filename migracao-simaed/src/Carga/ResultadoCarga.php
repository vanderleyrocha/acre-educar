<?php

namespace Acre\MigracaoSimaed\Carga;

final readonly class ResultadoCarga
{
    public function __construct(
        public int $cargaId,
        public string $etapa,
        public string $status,
        public int $lidas,
        public int $gravadas,
        public int $rejeitadas,
        public ?string $mensagem = null,
    ) {}

    public function falhou(): bool
    {
        return $this->status === ExecutorDeCarga::FALHOU;
    }
}
