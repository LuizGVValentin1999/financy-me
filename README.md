# Financy Me

Aplicacao web para controle financeiro domestico e operacional, com foco em categorias, contas, produtos, compras, estoque, importacao de NFC-e e consolidacao de indicadores na dashboard.

O projeto usa:

- Backend em Laravel 13
- Frontend em React + TypeScript com Inertia
- UI com Ant Design
- Banco SQLite no ambiente local
- Testes backend com Pest
- Testes end-to-end com Cypress

## Principais modulos

- Autenticacao de usuarios
- Gestao de casas (`house_id`) como contexto ativo da aplicacao
- Categorias e contas
- Cadastro de produtos estocaveis e nao estocaveis
- Compras manuais em wizard e importacao de NFC-e com revisao em etapas
- Movimentacao, consumo e saida de estoque
- Dashboard com abas de gastos, consumo e movimentacoes de conta

## Requisitos

Antes de iniciar, tenha instalado:

- PHP 8.3+
- Composer
- Node.js 20+ com npm
- SQLite 3

Ou só o Docker: veja [Rodando com Docker](#rodando-com-docker).

## Rodando com Docker

Sobe MySQL 8.4, a aplicação, a fila e o Vite sem precisar de PHP, Composer ou
MySQL instalados. As portas não colidem com outros projetos que usam 8000/5173/3307.

1. Crie o `.env` a partir do exemplo e troque o bloco de banco pelos valores do Docker:

```bash
cp .env.example .env
```

```dotenv
APP_URL=http://localhost:8001
DB_CONNECTION=mysql
DB_HOST=db
DB_PORT=3306
DB_DATABASE=financy_me
DB_USERNAME=root
DB_PASSWORD=root
```

2. Suba tudo:

```bash
npm run docker:dev   # docker compose up --build
```

Na primeira subida o container instala as dependências, gera o `APP_KEY`, roda as
migrations e cria a base demo (`demo@financyme.local` / `DEMO123`).

| Serviço | Endereço |
|---|---|
| Aplicação | http://localhost:8001 |
| Vite (HMR) | http://localhost:5174 |
| MySQL | `localhost:3308` (root / root, banco `financy_me`) |
| Mailpit (e-mails) | http://localhost:8026 |

Comandos do dia a dia rodam dentro do container `app`:

```bash
docker compose exec app php artisan test
docker compose exec app php artisan migrate
docker compose exec app composer require pacote/exemplo
docker compose exec app php artisan tinker
npm run docker:down   # para tudo (os dados do MySQL ficam no volume)
```

Os testes continuam em SQLite em memória (`phpunit.xml`) e não tocam no MySQL de
desenvolvimento. O `vendor/` fica no projeto para a IDE reconhecer as classes.

## Planejamento do mês

### Previsto × realizado

- Todo lançamento é **realizado** (pago/recebido) ou **previsto** (conta a pagar/receber).
- **Saldo atual** = saldo inicial + só o que já foi pago até hoje. Previstos e
  parcelas futuras de compras ficam de fora e entram só na projeção.
- "Hoje" é sempre o dia de Brasília (`App\Support\LocalDate`), mesmo com o app em UTC.

### Meu mês (`/month`, tela inicial)

Saldo de hoje, entradas e saídas do mês (realizado / pendente), quanto vai sobrar
no fim do mês, contas atrasadas, contas a pagar com botão "Paguei/Recebi",
orçamentos por categoria, fatura dos cartões e saldo por conta. Navega até 12
meses à frente.

### Contas fixas (`/recurring`)

- Salário, aluguel, assinaturas: mensais ou anuais, com dia de vencimento
  (dia 31 vira o último dia do mês).
- Cada conta fixa gera previstos até o fim do mês seguinte (`recurring:generate`,
  todo dia às 3h). Ao abrir um mês futuro, os previstos dele são gerados na hora.
- Um previsto apagado não volta. Editar a conta fixa refaz só os previstos futuros.
- **Assinaturas detectadas**: cobranças com a mesma descrição e valor parecido em
  3 meses ou mais (últimos 6 meses), com o custo anual. Um clique vira conta fixa.

### Open Finance + previstos

- O débito do banco dá baixa sozinho na conta prevista: mesmo valor até 7 dias de
  diferença, ou valor até 20% diferente (luz, água). O previsto vira pago com a
  data e o valor reais. "Desfazer" volta para previsto.
- **Fatura do cartão**: fechamento, vencimento, mínimo e limite vêm do Pluggy.
- **Regras automáticas**: "descrição contém X → importar / só sugerir categoria /
  ignorar". A regra mais específica (texto mais longo) ganha. Rodam a cada
  sincronização e pelo botão "Aplicar na fila agora".

### Orçamento e resumo semanal

- Orçamento mensal opcional em cada categoria; "Meu mês" mostra o gasto contra o
  orçamento (amarelo a partir de 80%, vermelho a partir de 100%).
- `summary:weekly` manda toda segunda às 8h um e-mail com o gasto da semana, as
  contas dos próximos 7 dias, as atrasadas, os orçamentos em alerta e a previsão
  do fim do mês. Cada pessoa liga ou desliga no Perfil.
- No Docker os e-mails caem no Mailpit: http://localhost:8026 (com
  `MAIL_MAILER=smtp`, `MAIL_HOST=mailpit`, `MAIL_PORT=1025` no `.env`).

## Open Finance (Meu Pluggy)

O menu **Open Finance** traz o extrato dos seus bancos e cartões e coloca as
transações numa fila de conciliação. Nada vira lançamento sem você confirmar.

Usa o **Meu Pluggy**, que é gratuito para ler os seus próprios dados (uso
pessoal). Usar dados de outras pessoas ou uso comercial exige plano pago da Pluggy.

### Configurar

1. Em https://passport.pluggy.ai/en/acesso-api, conecte seus bancos, crie um
   acesso à API e guarde o Client ID e o Client Secret (o secret aparece uma vez só).
2. No `.env`:

```dotenv
PLUGGY_CLIENT_ID=...
PLUGGY_CLIENT_SECRET=...
```

3. Reinicie o app (`docker compose restart app scheduler`).
4. Em **Open Finance › Conectar banco**, cole o **item ID** do banco (aparece em
   "Disponível na API" no Passport) e escolha a data inicial. Um banco por vez.
5. Vincule cada conta ou cartão do banco a uma conta do Financy Me (ou crie uma).

### Como funciona

- O Meu Pluggy atualiza os bancos uma vez por dia. O `bank:sync` busca as
  novidades às 7h e às 19h (serviço `scheduler` do Docker) e também pelo botão
  "Sincronizar".
- Só entram transações já lançadas pelo banco (`POSTED`). Pendentes esperam.
- Conta corrente: valor negativo é saída. Cartão: valor positivo é compra (saída),
  negativo é pagamento ou estorno (entrada).
- Na fila, cada transação pode ser:
  - **importada**: cria um lançamento com origem `bank_import` na conta vinculada;
  - **vinculada**: quando já existe lançamento na mesma conta, mesmo sentido e
    mesmo valor com até 3 dias de diferença (ex.: a compra da NFC-e e o débito no
    cartão), o sistema sugere vincular em vez de duplicar;
  - **ignorada**.
- A categoria usada da última vez para a mesma descrição é sugerida.
- "Desfazer" volta a transação para a fila. Se ela criou o lançamento, ele é
  apagado; se só foi vinculada, o lançamento original fica.
- A tela mostra o saldo no banco ao lado do saldo no Financy Me para você ver
  se falta conciliar algo.

Código: `app/Services/Pluggy/`, `app/Http/Controllers/BankController.php`,
`app/Console/Commands/SyncBankConnections.php`, `resources/js/Pages/Bank/`.

## Como executar depois de clonar

### 1. Clonar o repositorio

```bash
git clone git@github-pessoal:LuizGVValentin1999/financy-me.git
cd financy-me
```

### 2. Instalar dependencias

```bash
composer install
npm install
```

### 3. Criar e configurar o ambiente

Se o arquivo `.env` nao existir:

```bash
cp .env.example .env
```

Gere a chave da aplicacao:

```bash
php artisan key:generate
```

Crie o banco SQLite local, se necessario:

```bash
mkdir -p database
touch database/database.sqlite
```

### 4. Rodar as migrations

```bash
php artisan migrate
```

Se quiser popular o sistema com dados de demonstracao:

```bash
php artisan db:seed --class=DemoSystemSeeder
```

### 5. Subir o projeto

Em um terminal:

```bash
php artisan serve
```

Em outro terminal:

```bash
npm run dev
```

Depois acesse a URL exibida pelo Laravel, normalmente:

```text
http://127.0.0.1:8000
```

## Setup rapido

Se quiser fazer quase tudo em um comando, o projeto tem o script:

```bash
composer run setup
```

Esse script:

- instala dependencias PHP
- cria `.env` se nao existir
- gera `APP_KEY`
- roda migrations
- instala dependencias frontend
- gera build

## Base demo

Existe uma seeder de demonstracao com:

- casa `DEMO`
- 15 notas fiscais
- produtos estocaveis e nao estocaveis
- compras manuais
- saídas de estoque
- lançamentos financeiros

Credenciais:

- email: `demo@financyme.local`
- senha: `DEMO123`
- casa: codigo `demo`, senha `DEMO123`

## Comandos uteis

- Desenvolvimento completo: `composer run dev`
- Servidor frontend: `npm run dev`
- Build de producao: `npm run build`
- Lint frontend: `npm run lint`

## Testes

O projeto possui testes de backend e testes E2E.

### Testes backend

Executa toda a suite:

```bash
php artisan test
```

Ou usando o script do Composer:

```bash
composer test
```

Cobertura minima local:

```bash
composer test:coverage
```

### Testes end-to-end com Cypress

Os testes E2E usam:

- Laravel na porta `8000`
- Vite na porta `5180`
- banco dedicado `database/e2e.sqlite`

Rodar a suite completa:

```bash
npm run e2e:run
```

Abrir visualmente:

```bash
npm run e2e:open
```

Rodar contra producao:

```bash
npm run prod:e2e:smoke
npm run prod:e2e:full
npm run prod:e2e
```

## Rotas operacionais para hospedagem sem terminal

Se a sua hospedagem nao oferece acesso SSH/terminal, o projeto agora tem rotas opcionais para tarefas operacionais.

Essas rotas ficam desligadas por padrao. Para habilitar em producao, configure no `.env`:

```env
OPS_ROUTE_ENABLED=true
OPS_ROUTE_TOKEN=coloque-um-token-longo-e-dificil-aqui
```

Rotas disponiveis:

- `GET /api/ops/migrate`
- `GET /api/ops/optimize-clear`
- `POST /api/ops/migrate`
- `POST /api/ops/optimize-clear`

Autenticacao:

- enviar header `X-Deploy-Token: seu-token` (token na query string nao e aceito: vazaria em logs e historico)

Exemplo com `curl`:

```bash
curl -X POST https://seu-dominio.com/api/ops/migrate \
  -H "X-Deploy-Token: seu-token"
```

Exemplo para limpar caches:

```bash
curl -X POST https://seu-dominio.com/api/ops/optimize-clear \
  -H "X-Deploy-Token: seu-token"
```

Observacao importante:

- existe rota para `migrate --force`
- nao existe rota para `migrate:fresh`, porque isso apagaria os dados de producao
- depois do deploy, o ideal e desligar novamente com `OPS_ROUTE_ENABLED=false`

Recriar apenas o banco E2E:

```bash
npm run e2e:reset-db
```

Se voce ja estiver com os servidores corretos rodando, tambem pode usar:

```bash
npm run cypress:run
npm run cypress:open
```

### O que o fluxo E2E cobre

As specs atuais cobrem jornadas como:

- autenticacao
- fluxo financeiro
- cadastro e compra de produtos
- importacao de NFC-e com revisao em etapas
- saida de estoque
- jornada completa ponta a ponta

Os arquivos ficam em:

```text
cypress/e2e/
```

## Observacoes do dominio

- O sistema e multi-tenant por casa, usando `house_id`
- Os dados de negocio devem sempre respeitar a casa ativa do usuario
- O projeto trabalha com compras, estoque, contas e lancamentos financeiros sincronizados

## Estrutura principal

```text
app/            Backend Laravel
resources/js/   Frontend React + Inertia
resources/css/  Estilos
database/       Migrations e arquivos SQLite
tests/          Testes backend
cypress/        Testes E2E
```

## Verificacao rapida apos setup

Depois de configurar o ambiente, a validacao minima recomendada e:

```bash
php artisan test
npm run build
npm run e2e:run
```
