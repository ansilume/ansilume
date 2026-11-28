/*
 * The project file reader (views/project-file/view.php): highlights the
 * file's text in the browser when the page asks for it.
 *
 * The page sends the text encoded in the <code> element of
 * [data-project-file-content], the CodeMirror mode of its language in
 * data-language, and data-highlight="1" only while the text is small enough
 * to highlight (ProjectFileDisplay::highlights()). CodeMirror.runMode()
 * (addon/runmode) reads the element's text (textContent) and hands each
 * token to a callback, which writes it as a text node, in a span whose
 * classes name it (cm-keyword, cm-string, ...; web/css/project-file.css
 * colours them), into a fragment that then replaces the element's text: the
 * file's content is never parsed as markup. The callback keeps every token
 * as it is: given an element, runMode would turn tabs into spaces, and a
 * copied line would no longer be the file's. Without CodeMirror, or when a
 * mode fails, the text stays as the server sent it.
 */
(function () {
    'use strict';

    function highlight(container) {
        if (container.getAttribute('data-highlight') !== '1') {
            return;
        }
        var mode = container.getAttribute('data-language');
        var code = container.querySelector('code');
        var codeMirror = window.CodeMirror;
        if (!mode || !code || !codeMirror || typeof codeMirror.runMode !== 'function') {
            return;
        }
        var tokens = document.createDocumentFragment();
        try {
            codeMirror.runMode(code.textContent, mode, function (text, style) {
                var node = document.createTextNode(text);
                if (style) {
                    var span = document.createElement('span');
                    span.className = 'cm-' + style.replace(/ +/g, ' cm-');
                    span.appendChild(node);
                    tokens.appendChild(span);
                } else {
                    tokens.appendChild(node);
                }
            });
        } catch (e) {
            return;
        }
        code.textContent = '';
        code.appendChild(tokens);
    }

    var containers = document.querySelectorAll('[data-project-file-content]');
    for (var i = 0; i < containers.length; i++) {
        highlight(containers[i]);
    }
})();
