# Orchestra AI para WordPress

Plugin que liga um site WordPress ao [Orchestra AI](https://orchestra.homemmaquina.com.br), da Homem Máquina.

O Orchestra AI conecta o assistente de IA que a pessoa já usa (Claude, ChatGPT) às ferramentas do negócio dela. Neste site, o plugin faz duas coisas:

1. **Conexão por código.** No menu Orchestra AI do painel, a pessoa gera um código de conexão e cola no Orchestra AI. O código é uma senha de aplicativo do WordPress criada para o usuário logado. Aparece uma vez, não fica guardado pelo plugin e pode ser revogado na mesma tela.
2. **Leitura do que a API padrão não mostra.** Rotas em `/wp-json/orchestra/v1`, todas autenticadas. Só a rota do Elementor grava:

| Rota | O que devolve | Permissão |
|---|---|---|
| `/info` | Versões do WordPress, PHP, tema e plugins; construtores detectados | `edit_posts` |
| `/design` | Cores, fontes, espaçamentos, larguras, modelos de página, padrões de bloco e kit do Elementor | `edit_posts` |
| `/rendered/{id}` | HTML da página como o visitante recebe, títulos em ordem, imagens sem texto alternativo | `edit_post` no item |
| `/structure/{id}` | Construtor usado e árvore de seções (blocos, Elementor) | `edit_post` no item |
| `/search?term=` | Onde um texto aparece no site, sem alterar nada | `edit_others_posts` |
| `/options` | Configurações gerais de uma lista fechada | `manage_options` |
| `/elementor/{id}` (GET) | Textos de cada elemento de uma página do Elementor, com ID e chave de cada campo | `edit_post` no item |
| `/elementor/{id}` (POST) | Troca textos (`changes`), copia layout de uma página de referência (`copy_from`), grava a árvore (`elements`) ou desfaz (`restore_revision`) | `edit_post` no item e permissão do Elementor |

Fora do Elementor, criar e editar conteúdo usa a API padrão do WordPress. Nos dois casos vale o nível que a pessoa escolhe no Orchestra AI (só ler, rascunhos, publicar com aprovação ou publicar direto).

## Requisitos

WordPress 5.9 ou mais novo, PHP 7.4 ou mais novo, site em HTTPS.

## Instalação

1. Baixe o `.zip` deste repositório (ou de `https://orchestra.homemmaquina.com.br/downloads/orchestra-ai.zip`).
2. No WordPress: Plugins → Adicionar novo → Enviar plugin. Ative.
3. Abra o menu Orchestra AI e gere o código de conexão.

## Estado

Versão 0.3.0. Ainda não publicado no diretório do WordPress.org.

## Licença

GPL-2.0-or-later.
