import grapesjs from 'grapesjs';
import grapesjsmjml from 'grapesjs-mjml';
import mjml2html from 'mjml-browser';

window.addEventListener('load', () => {
    grapesjs.plugins.add('grapesjs-mjml', grapesjsmjml);

    document.querySelectorAll('.lle_hermes_mjml_editor').forEach((e) => {
        let input = document.querySelector(e.dataset.input);

        // The source comes from an attribute, not from the markup of the container: see the widget template.
        let editor = grapesjs.init({
            components: e.dataset.mjml,
            fromElement: false,
            storageManager: { type: null },
            container: e,
            plugins: ['grapesjs-mjml'],
            noticeOnUnload: false,
        });

        editor.RichTextEditor.add('indent', {
            icon: '→',
            attributes: { title: 'Indent' },
            result: rte => rte.exec('indent'),
        });
        editor.RichTextEditor.add('outdent', {
            icon: '←',
            attributes: { title: 'Outdent' },
            result: rte => rte.exec('outdent'),
        });
        editor.RichTextEditor.add('insertOrderedList', {
            icon: '1.',
            attributes: { title: 'Numbered List' },
            result: rte => rte.exec('insertOrderedList'),
        });
        editor.RichTextEditor.add('insertUnorderedList', {
            icon: '•',
            attributes: { title: 'Bulleted List' },
            result: rte => rte.exec('insertUnorderedList'),
        });

        function update() {
            let mjml = editor.getHtml();

            input.value = JSON.stringify({
                mjml: mjml,
                html: mjml2html(mjml),
            });
        }

        update();

        editor.on('update', () => {
            update();
        });
        editor.on('modal:open', () => {
            const button = document.querySelector('.gjs-btn-prim');
            if (button) {
                button.setAttribute('type', 'button');
            }
        });
    });
});
