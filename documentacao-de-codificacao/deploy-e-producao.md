# Deploy e producao

## Objetivo

Registrar o fluxo pratico de build, publicacao e operacao do sistema em producao.

## Stack de producao

O projeto usa:

- Laravel
- Inertia
- React
- Vite
- Antd

## Cache da aplicacao instalada

O app instalado usa:

- `service worker` em `public/sw.js`
- versao de dados por casa via cache do Laravel

Requisito importante:

- o `CACHE_STORE` de producao precisa ser persistente

Valores adequados:

- `file`
- `redis`
- `database`

Evitar em producao:

- `array`

Se `CACHE_STORE=array`, a versao por casa nao persiste entre requests e a invalidacao do cache dinamico perde consistencia.

## Build frontend

Comando:

```bash
npm run build
```

Resultado:

- `public/build/manifest.json`
- `public/build/assets/*`

Regra:

- `manifest.json` e `assets` devem sempre ser do mesmo build
- nao subir `manifest.json` isolado

## Raiz publica correta

O ideal e o servidor apontar para:

- pasta `public`

Se a hospedagem não permitir isso, a raiz precisa se comportar como a `public`.

## Cadastro público

Por padrão qualquer pessoa pode criar conta. Para fechar:

```env
REGISTRATION_ENABLED=false
```

Depois rode o `optimize-clear`. A rota `/register` deixa de existir e o link "Criar conta" some do login. Quem já tem conta continua entrando normalmente.

Para alguém novo da família entrar numa casa, ligue de novo (`true`), faça o cadastro e desligue.

## Caso de hospedagem sem terminal

O projeto possui rotas operacionais:

- `GET|POST /api/ops/migrate`
- `GET|POST /api/ops/optimize-clear`

Arquivos envolvidos:

- `routes/api.php`
- `app/Http/Controllers/OperationsController.php`
- `config/operations.php`

Variaveis:

```env
OPS_ROUTE_ENABLED=false
OPS_ROUTE_TOKEN=
```

## Como habilitar temporariamente

No `.env`:

```env
OPS_ROUTE_ENABLED=true
OPS_ROUTE_TOKEN=token-forte-aqui
```

Exemplos:

```bash
curl -X POST -H "X-Deploy-Token: SEU_TOKEN" https://seu-dominio.com/api/ops/migrate
curl -X POST -H "X-Deploy-Token: SEU_TOKEN" https://seu-dominio.com/api/ops/optimize-clear
```

O token so e aceito no header `X-Deploy-Token` (nunca na query string).

Depois do uso:

```env
OPS_ROUTE_ENABLED=false
```

## Regras de seguranca para rotas operacionais

- usar token longo e dificil
- habilitar so durante deploy/manutencao
- desligar apos uso
- nao criar rotas destrutivas como `migrate:fresh` em producao

## Sequencia recomendada de deploy

1. subir codigo backend
2. subir `public/build` completo
3. revisar `.env`
4. rodar `optimize-clear`
5. rodar `migrate`
6. validar login e dashboard
7. desligar rotas operacionais

## Problemas comuns de producao

### 1. Tela branca

Causas comuns:

- assets do Vite nao publicados corretamente
- `/build/...` devolvendo HTML em vez de JS
- `manifest.json` e `assets` de builds diferentes

Como validar:

- abrir `/build/manifest.json`
- abrir um `.js` referenciado no manifest

Esses arquivos devem retornar:

- JSON para o manifest
- JavaScript real para os assets

### 2. MIME type de `text/html` para arquivos JS

Isso indica que:

- o servidor esta reescrevendo `/build/...` para o Laravel
- ou os arquivos nao existem na raiz publica correta

### 3. Erro de banco em producao

Exemplo comum:

- credenciais erradas no `.env`
- usuario MySQL sem permissao no banco

Validacao:

- corrigir `.env`
- rodar `optimize-clear`
- testar rota operacional de migrate

## Build na hospedagem

Se a hospedagem nao tiver ambiente de Node completo:

- faca o build localmente
- suba `public/build` pronto

Nao dependa de:

- `npm run build` no servidor compartilhado

## Seeder demo

Para subir o sistema com massa de dados de apresentacao:

```bash
php artisan db:seed --class=DemoSystemSeeder
```

A base demo inclui hoje:

- casa demo
- produtos e servicos
- compras manuais
- 15 notas fiscais
- saidas de estoque
- movimentacoes financeiras

## Produção e Cypress

Scripts disponiveis:

- `npm run prod:open`
- `npm run prod:e2e:smoke`
- `npm run prod:e2e:full`
- `npm run prod:e2e`

Regra:

- comece por smoke
- use full apenas com consciencia do impacto
- o cleanup automatico depende de `registerAndLogin()`
- o fluxo full em producao depende tambem da disponibilidade externa da consulta de NFC-e

## Checklist final de deploy

- `public/build` atualizado
- `.env` correto
- banco acessivel
- `optimize-clear` executado
- migrations aplicadas
- login funciona
- dashboard funciona
- rotas operacionais desligadas
