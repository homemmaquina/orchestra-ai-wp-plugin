/* Orchestra AI: botão de copiar o código de conexão. */
(function () {
    var button = document.getElementById('orq-copy');
    var field = document.getElementById('orq-code');
    if (!button || !field) {
        return;
    }
    field.addEventListener('click', function () { field.select(); });
    button.addEventListener('click', function () {
        field.select();
        var done = function () { button.textContent = (window.orchestraAi && window.orchestraAi.copied) || 'Copied'; };
        if (navigator.clipboard) {
            navigator.clipboard.writeText(field.value).then(done);
        } else {
            document.execCommand('copy');
            done();
        }
    });
})();
