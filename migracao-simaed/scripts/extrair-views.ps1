<#
.SYNOPSIS
Exporta views do schema integracao do SIMAED para a area intermediaria.

.DESCRIPTION
Para cada view gera dois arquivos na pasta de saida:
- <view>.cols: uma linha por coluna, "nome<TAB>tipo", na ordem da view;
- <view>.dat: dados exportados pelo bcp em UTF-8, com campos separados por
  0x1F e linhas por 0x1E.

Depois, carregue no PostgreSQL com:
  php artisan acre:simaed:staging <views> --dir=<pasta>

Precisa do sqlcmd e do bcp no PATH e de acesso de leitura ao banco
SIMAED_INTEGRACAO com autenticacao do Windows.

.EXAMPLE
.\extrair-views.ps1 -Views turno,escola -Saida C:\simaed-dados\extracao

.EXAMPLE
.\extrair-views.ps1 -Views matricula -Saida C:\simaed-dados\extracao -Filtro 'ano_letivo = 2025'
#>
param(
    [Parameter(Mandatory = $true)][string[]]$Views,
    [Parameter(Mandatory = $true)][string]$Saida,
    # lpc: = memoria compartilhada. A instancia local nao aceita conexoes de
    # rede, e o go-sqlcmd so a encontra com esse prefixo.
    [string]$Servidor = 'lpc:.\SIMAED',
    [string]$Banco = 'SIMAED_INTEGRACAO',
    # Clausula WHERE aplicada a todas as views da chamada (sem a palavra WHERE).
    [string]$Filtro = ''
)

$ErrorActionPreference = 'Stop'
$utf8 = New-Object System.Text.UTF8Encoding $false

New-Item -ItemType Directory -Force -Path $Saida | Out-Null

foreach ($view in $Views) {
    if ($view -cnotmatch '^[a-z_][a-z0-9_]*$') {
        throw "Nome de view invalido: $view"
    }

    $consulta = "SET NOCOUNT ON; SELECT COLUMN_NAME + CHAR(9) + DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS " +
        "WHERE TABLE_SCHEMA = 'integracao' AND TABLE_NAME = '$view' ORDER BY ORDINAL_POSITION"

    $colunas = & sqlcmd -S $Servidor -E -C -d $Banco -h -1 -W -Q $consulta
    if ($LASTEXITCODE -ne 0) {
        throw "sqlcmd falhou ao ler as colunas de integracao.$view"
    }

    $colunas = @($colunas | Where-Object { $_ -and $_.Trim() } | ForEach-Object { $_.TrimEnd() })
    if ($colunas.Count -eq 0) {
        throw "View integracao.$view nao encontrada em $Banco"
    }

    [System.IO.File]::WriteAllText((Join-Path $Saida "$view.cols"), (($colunas -join "`n") + "`n"), $utf8)

    $lista = ($colunas | ForEach-Object { '[' + ($_ -split "`t")[0] + ']' }) -join ', '
    $select = "SELECT $lista FROM integracao.[$view]"
    if ($Filtro) {
        $select += " WHERE $Filtro"
    }

    $dat = Join-Path $Saida "$view.dat"
    # -u confia no certificado do servidor (o driver ODBC 18 exige criptografia),
    # como o -C do sqlcmd.
    & bcp $select queryout $dat -S $Servidor -T -u -d $Banco -c -C 65001 -t 0x1F -r 0x1E
    if ($LASTEXITCODE -ne 0) {
        throw "bcp falhou ao exportar integracao.$view"
    }

    Write-Host "integracao.$view exportada para $dat"
}
