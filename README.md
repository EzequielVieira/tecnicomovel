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
- **Responder o formulário do chamado**, se o plugin [`templateforms`](https://github.com/EzequielVieira/templateforms) estiver ativo (1.1.0 ou mais novo para observação, fotos e faixa de valores). Ele é opcional.

## Instalação

Requisitos: GLPI 11.0 e PHP 8.2 ou mais novo.

1. Copie esta pasta para `plugins/tecnicomovel` no servidor do GLPI. O nome da pasta precisa ser esse.
2. No GLPI, em **Configurar > Plug-ins**, instale e ative **Técnico Móvel**.

Para atualizar, substitua a pasta pela versão nova. O GLPI desativa o plugin até você clicar em **Atualizar** e depois em **Ativar**, na mesma tela. A atualização limpa o cache das telas do GLPI, para a versão nova aparecer na hora.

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

O visual tem cabeçalho azul-marinho, abas das filas com contagem, cartões brancos e a barra de navegação flutuante embaixo (no tablet, um trilho à esquerda). As telas seguem o tema claro ou escuro do aparelho. Para fixar um deles, toque no ícone de usuário na lista de chamados e escolha em **Aparência**. A escolha vale só para aquele aparelho.

Também há uma entrada em **Assistência > Técnico Móvel** e, em telas pequenas, um botão na página inicial do GLPI.

Para ter o ícone no aparelho, abra o endereço e escolha **Adicionar à tela inicial** no menu do navegador (no iPhone, pelo botão Compartilhar do Safari).

### Formulário

O formulário já vem aberto na tela do chamado, logo abaixo de quem é o responsável. Cada
resposta é salva sozinha assim que o técnico toca ou sai do campo, sem botão de salvar. Se a
rede cair, as respostas que faltaram enviar ficam marcadas e são enviadas quando a conexão
voltar; antes disso, sair da tela pede confirmação.

- **Sim / Não / Não se aplica** e listas curtas aparecem como botões. Tocar de novo na opção
  marcada limpa a resposta.
- **Número** mostra a unidade e a faixa esperada. Fora da faixa aparece **Não conforme**.
- **Observação** e **Foto** aparecem embaixo da pergunta quando o modelo permite. A foto é
  tirada pela câmera, reduzida no aparelho e pode ser removida por quem enviou.
- O topo mostra o andamento e o que falta. Ao tocar em **Solucionar** com pendência, a folha
  mostra o que falta e o botão **Ir para o que falta** leva até a pergunta.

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

## Licença

GPL versão 3 ou posterior (veja `LICENSE`).
