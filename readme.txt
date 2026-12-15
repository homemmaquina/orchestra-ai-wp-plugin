=== Orchestra AI ===
Contributors: homemmaquina
Requires at least: 5.9
Tested up to: 6.8
Requires PHP: 7.4
Stable tag: 0.3.0
License: GPLv2 or later

Liga o seu site ao Orchestra AI com um código de conexão e mostra ao assistente o tema, a página como ela aparece e a estrutura do construtor.

== Description ==

O Orchestra AI liga o seu assistente de IA (Claude, ChatGPT) ao seu site. Sem este plugin ele já lê e escreve páginas e posts pela API padrão do WordPress. Com o plugin, o assistente também enxerga:

* as cores, fontes, espaçamentos e larguras definidos pelo tema (e pelo Elementor, se houver);
* a página como o visitante recebe, com os títulos em ordem e as imagens sem texto alternativo;
* como cada página é montada (blocos, Elementor, Divi, WPBakery);
* onde um texto aparece no site, sem alterar nada;
* versões do WordPress, do PHP, do tema e dos plugins.

As rotas do plugin só leem, com uma exceção: em páginas do Elementor ele também grava, pelo próprio Elementor, guardando revisão. Todas exigem um usuário autenticado e respeitam as permissões dele. O código de conexão é uma senha de aplicativo do WordPress criada para o seu usuário: aparece uma vez, não é guardado pelo plugin e pode ser revogado na mesma tela.

== Installation ==

1. Envie o arquivo .zip em Plugins > Adicionar novo > Enviar plugin e ative.
2. Abra o menu Orchestra AI no painel e clique em Gerar código de conexão.
3. Cole o código na página do conector WordPress, no Orchestra AI.

== Changelog ==

= 0.3.0 =
* Elementor: ler os textos de cada elemento, trocar textos, criar página a partir de uma de referência e desfazer por revisão.

= 0.2.0 =
* Tela no painel com código de conexão, lista de conexões e revogação.

= 0.1.0 =
* Rotas de leitura: info, design, rendered, structure, search, options.
