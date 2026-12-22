# Acre Educar

Aplicação de gestão escolar para a rede estadual do Acre, construída sobre o
núcleo do [i-Educar](https://github.com/portabilis/i-educar) e pensada para ser
cedida também às redes municipais do estado.

## Como se relaciona com o i-Educar

- O **núcleo** é o i-Educar, usado sem alterações próprias. Correções e melhorias
  que servem a todos são enviadas ao projeto original como pull request, a partir
  do fork [vanderleyrocha/i-educar](https://github.com/vanderleyrocha/i-educar).
- **Este repositório** guarda o que é específico do Acre: pacotes carregados pelo
  i-Educar (`composer plug-and-play`), documentação e configuração de implantação.
  Tem versões e ciclo de vida próprios.

## Uso local

Este repositório é clonado dentro do núcleo, na pasta de pacotes:

```bash
git clone https://github.com/vanderleyrocha/i-educar.git
cd i-educar
git clone https://github.com/vanderleyrocha/acre-educar.git packages/acre
```

O nome da pasta importa: o i-Educar só reconhece pacotes em
`packages/*/*/composer.json`. Com o clone em `packages/acre`, cada módulo deste
repositório fica em `packages/acre/<módulo>` e é carregado como um pacote.

## Pacotes

| Pacote | Para que serve |
| --- | --- |
| [`migracao-simaed`](migracao-simaed/) | Migração dos dados do SIMAED: área intermediária, de-para, cargas por etapa e conferência. Em construção |
| [`compat-relatorios`](compat-relatorios/) | Provisório. Recria as funções do schema `relatorio` e a extensão `hstore` que o i-Educar 2.12 removeu e que o pacote de relatórios 2.11 ainda usa |

## Licença

GPL-2.0-or-later, a mesma do i-Educar. Veja [LICENSE](LICENSE).
