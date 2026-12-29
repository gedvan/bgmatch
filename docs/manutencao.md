# Manutenção

O que as rotinas de manutenção precisam saber sobre o BGMatch. Rascunho de 29/12/2026: o que ainda não foi decidido está como "A definir".

## Repositórios

| Repositório | O que é | Base dos PRs |
|---|---|---|
| `gedvan/bgmatch` | API em Lumen 8 (PHP 8.3) e site em Vue 2 | `master` |
| `rodrigor/bgmatch-mcp` | Servidor MCP em TypeScript (Node 22), que usa a API | `main` |

Um push em `master` do `bgmatch` dispara a publicação da imagem Docker (`.github/workflows/docker-image.yml`). O deploy no servidor não é feito pelo workflow.

Responsável por aprovar PRs e propostas: A definir.

## Comandos

`bgmatch`:

```bash
composer install
npm ci
npm run build                # compila o site
php artisan migrate          # exige Postgres e .env (copie de .env.example)
vendor/bin/phpunit
composer audit
npm audit
```

`bgmatch-mcp`:

```bash
npm ci
npm test
npm run build
npm audit
```

## Onde rodar a suíte

No ambiente da própria rotina, com um Postgres descartável. Nenhum dos dois repositórios executa testes no CI.

O `bgmatch` só tem o teste de exemplo do Lumen, que falha porque a página inicial não devolve mais a versão do framework. Até haver testes (issue #42), toda mudança na API precisa ser conferida em banco local, e o PR diz como.

## Acessos

| Recurso | Acesso das rotinas |
|---|---|
| Banco de produção | A definir (hoje, nenhum) |
| Logs da API e do MCP | A definir (hoje, nenhum) |
| Servidor | A definir (hoje, nenhum) |
| Backup | A definir: local, frequência e acesso |

Senha, token e endereço de acesso não entram neste arquivo.

## O que não tocar

- Dados de produção. O MCP grava na produção, então as rotinas não usam as ferramentas dele que registram, editam ou excluem.
- A atualização do acervo pela Ludopedia (`POST /api/jogos/atualiza`), fora de banco local.
- Migrations já aplicadas. Mudança de esquema entra como migration nova.

## Regras críticas

- **Ranking:** cada época tem sua classe em `app/Services/Ranking/`: 2019 a 2021, 2022 e 2023, e 2024 em diante. Mudança de regra entra como classe nova, para não reescrever rankings passados.
- **Mês concluído:** as estrelas de 2024 em diante só saem depois que o mês termina, pelo horário de `APP_TIMEZONE`.
- **Jogos do BGG:** têm id 10.000.000 + id no BGG e slug `bgg-<id>`, e ficam fora da sincronização com a Ludopedia.
- **Contrato com o MCP:** o `bgmatch-mcp` depende dos campos e dos erros `{"erro": "..."}` da API. Mudança de resposta precisa ser conferida nos dois repositórios.

## Prazos de guarda

Não há tabela de log nem temporária. Partidas, jogos, jogadores e usuários ficam sem prazo. Logs do servidor: A definir.

## Rotinas

Aprovadas pelo Rodrigo em 29/12/2026, no horário de Fortaleza:

| Rotina | Quando | Situação |
|---|---|---|
| Fila de achados | Sábado, 4h16 | Ligada |
| Segurança | Dia 6 do mês, 3h19 | Ligada |
| Dependências e versões | Dia 20 do mês, 3h23 | Ligada |
| Banco: consultas, esquema e restauração | Mensal | Desligada, depende de acesso |
| Erros de produção | Mensal | Desligada, depende de acesso |

## Aceito como está

Nada registrado.
