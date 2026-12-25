// O servidor manda o resultado das ações como flash (success/error/info), e o
// FlashToaster mostra essa mensagem. As telas também chamam message.success no
// onSuccess; se o servidor acabou de falar, a mensagem da tela é descartada.
// Isso evita toast duplicado e "sucesso" exibido junto de um erro do servidor.
let lastServerFlashAt = 0;

export function markServerFlash() {
    lastServerFlashAt = Date.now();
}

export function serverJustFlashed() {
    return Date.now() - lastServerFlashAt < 1500;
}
