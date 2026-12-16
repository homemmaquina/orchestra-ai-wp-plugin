# Orchestra AI para WordPress

Plugin que liga um site WordPress ao [Orchestra AI](https://askorchestra.com), da Homem Máquina.

O Orchestra AI conecta o assistente de IA que a pessoa já usa (Claude, ChatGPT) às ferramentas do negócio dela. Neste site, o plugin faz três coisas:

1. **Autorização pelo site (0.4).** A pessoa pede no Orchestra AI; o Orchestra confere o plugin pela rota pública `GET /wp-json/orchestra-ai/v1/ping` e manda o navegador para `wp-admin/admin.php?page=orchestra-ai&orchestra_request=<id>`. A tela lê o pedido no Orchestra (`GET {ORCHESTRA_AI_APP}/api/wordpress/pedidos/{id}`), confere o domínio e a validade e mostra quem pede e como qual usuário. Ao aprovar, cria a senha de aplicativo `Orchestra AI · <Nome>`, guarda os metadados na opção `orchestra_ai_links` (pela uuid da senha) e entrega a senha no corpo de `POST .../concluir`. Recusar avisa `POST .../recusar`.
2. **Teto por conexão.** `read`, `draft` ou `publish`, aplicado pelo WordPress (`includes/links.php`): em escrita feita com a senha, `user_has_cap` e `map_meta_cap` tiram o que passa do teto e `rest_pre_dispatch` barra qualquer escrita no teto `read`. Leitura (GET) não é limitada. Senha sem metadados (código antigo) segue as permissões do usuário. Quem tem `manage_options` vê todas as conexões do site, revoga e muda o teto; os demais, só as suas. O código de conexão (`orq1.`) continua em "Outra forma de conectar".
3. **Leitura do que a API padrão não mostra.** Rotas em `/wp-json/orchestra/v1`, todas autenticadas. Só a rota do Elementor grava:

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

1. Baixe o `.zip` deste repositório (ou de `https://askorchestra.com/downloads/orchestra-ai.zip`).
2. No WordPress: Plugins → Adicionar novo → Enviar plugin. Ative.
3. No Orchestra AI, conector WordPress, escolha "Autorizar pelo site" e aprove no painel do site.

Textos em inglês na base, com tradução `languages/orchestra-ai-pt_BR.po`/`.mo` (gerar o `.mo` com `msgfmt -o languages/orchestra-ai-pt_BR.mo languages/orchestra-ai-pt_BR.po`; o `.pot` sai do `xgettext`).

## Estado

Versão 0.4.0, preparada para o diretório do WordPress.org (ainda não enviada).

## Licença

GPL-2.0-or-later.
