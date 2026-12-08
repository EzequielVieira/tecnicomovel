# Técnico Móvel

Plugin para GLPI 11 com telas próprias para celular e tablet. O técnico atende e abre chamados, tanto os normais quanto os criados por recorrência, com o mesmo login e as mesmas permissões do GLPI.

## O que dá para fazer

- **Ver a fila:** meus, do grupo, novos e todos, com busca por número, título ou requerente, filtro e ordem.
- **Ver a agenda:** tarefas de chamados planejadas para o técnico, em ordem de horário: hoje, os próximos 6 dias e as atrasadas.
- **Chegar ao local:** um botão abre o mapa com o endereço da localização do chamado.
- **Atender:** assumir, registrar acompanhamento, registrar tarefa com tempo gasto, anexar fotos e arquivos, solucionar.
- **Abrir chamado:** comum ou a partir de um modelo do GLPI. Campos obrigatórios, ocultos, preenchidos e somente leitura do modelo são respeitados.
- **Vincular equipamento:** busca por nome, número de inventário ou de série. A ficha do equipamento mostra os chamados abertos dele e permite abrir outro.
- **Gerar relatório em PDF:** dados do chamado, acompanhamentos, tarefas com tempo, formulário respondido, solução e fotos.
- **Responder o formulário do chamado**, se o plugin [`templateforms`](https://github.com/EzequielVieira/templateforms) estiver ativo. Ele é opcional.

## Instalação

Requisitos: GLPI 11.0 e PHP 8.2 ou mais novo.

1. Copie esta pasta para `plugins/tecnicomovel` no servidor do GLPI. O nome da pasta precisa ser esse. A pasta `dev` é só para testes e não deve ir para produção.
2. No GLPI, em **Configurar > Plug-ins**, instale e ative **Técnico Móvel**.

Para atualizar, substitua a pasta pela versão nova. O GLPI desativa o plugin até você clicar em **Atualizar** e depois em **Ativar**, na mesma tela.

O plugin não cria tabelas e não altera arquivos do GLPI. Desinstalar não apaga nenhum chamado.

### HTTPS

Use HTTPS no GLPI. Sem ele os navegadores bloqueiam:

- o compartilhamento direto do PDF (o relatório abre no navegador);
- em alguns aparelhos, a instalação como aplicativo.

### Tamanho dos arquivos

As fotos são reduzidas no aparelho para até 1920 px antes do envio, no máximo 10 arquivos por vez. Valem os limites `upload_max_filesize` e `post_max_size` do PHP e os tipos de documento liberados no GLPI.

## Uso

Endereço: `https://seu-glpi/plugins/tecnicomovel/`

No celular, a tarefa, a foto, o vínculo de equipamento e o relatório ficam no botão **⋮** do chamado.

As telas seguem o tema claro ou escuro do aparelho. Para fixar um deles, toque no ícone de usuário na lista de chamados e escolha em **Aparência**. A escolha vale só para aquele aparelho.

Também há uma entrada em **Assistência > Técnico Móvel** e, em telas pequenas, um botão na página inicial do GLPI.

Para ter o ícone no aparelho, abra o endereço e escolha **Adicionar à tela inicial** no menu do navegador (no iPhone, pelo botão Compartilhar do Safari).

### Agenda

Mostra as tarefas que têm data e horário e em que o técnico é o responsável. Quem planeja é o GLPI: na tarefa do chamado, escolha o técnico e use **Planejar esta tarefa**.

### Como chegar

O botão aparece quando a localização do chamado tem endereço ou coordenadas em **Configurar > Listas suspensas > Localizações**. Se a sala não tiver, vale o do nível acima, como o prédio. As coordenadas têm preferência. O endereço só é enviado ao Google Maps quando o técnico toca no botão.

### Se a conexão cair

O plugin precisa de rede. Se ela cair durante um envio, o texto e as fotos continuam na tela: toque em enviar de novo. Se o GLPI já tinha recebido o primeiro envio, ele não é gravado em dobro.

### Relatório em PDF

Acompanhamentos e tarefas **privados**, e os anexos deles, ficam fora do relatório, porque ele pode ser entregue ao cliente. O tempo das tarefas privadas também não entra na soma.

## Permissões

Todas as ações são verificadas no servidor com os direitos do perfil no GLPI. O que o perfil não permite não aparece na tela e é recusado se for enviado.

- **Técnico:** conforme os direitos do perfil e da entidade.
- **Somente leitura:** vê os chamados e gera o relatório.
- **Autoatendimento:** não entra. Quem usa a interface simplificada continua no portal do GLPI.

## Limites conhecidos

- Se um modelo exigir um campo que não existe nestas telas, elas avisam e o chamado deve ser aberto na tela completa do GLPI.
- O GLPI não guarda no chamado a informação de que ele veio de uma recorrência. Por isso os dois tipos aparecem juntos na fila, sem marca.
- As telas são só em português do Brasil.

## Ambiente de teste

Precisa de Docker e Node.js 20 ou mais novo. O `templateforms` é procurado em `../templateforms`; para outro lugar, defina `TEMPLATEFORMS_DIR`. Os testes do formulário precisam dele.

```sh
sh dev/reset.sh      # apaga e recria o GLPI de teste em http://localhost:8095
node dev/test.mjs    # testes de ponta a ponta; rode logo após o reset, porque eles alteram os dados
```

Contas de teste: `tech`, `leitura` e `post-only` (senhas em `dev/seed.php`).

Para manter o primeiro ambiente intacto, use um segundo:

```sh
export COMPOSE_PROJECT_NAME=glpi-tecnicomovel-2 GLPI_PORT=8096
sh dev/reset.sh
GLPI_URL=http://localhost:8096 node dev/test.mjs
```

Ao mudar um arquivo `.twig`, limpe o cache: `docker exec -u www-data glpi-tecnicomovel-glpi-1 php bin/console cache:clear`.

## Licença

GPL versão 3 ou posterior (veja `LICENSE`).
