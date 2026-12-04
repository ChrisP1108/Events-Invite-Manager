/**
 * "Files" field — attach PDFs (invoices, quotes, contracts, receipts) or
 * images from the WordPress Media Library.
 *
 * Used on the budget plan line-item form, the Budget Line Items library form
 * and the event Notes form. Each `.eim-files` container (rendered by
 * AbstractAdminPage::filesFieldMarkup()) becomes a FilePicker, registered as
 * window.eimFilePickers[<container id>] so other scripts can load a row's
 * files (setFiles) or clear the field (clear).
 *
 * A file object is { id, title, filename, url, mime, kind, thumb_url, size },
 * the shape FileAttachment::describe() returns; kind is 'image', 'pdf' or
 * 'file'.
 */
(() => {
    'use strict';

    class FilePicker {
        /** @type {HTMLElement} */
        #root;

        /** @type {HTMLUListElement|null} */
        #list;

        /** @type {HTMLElement|null} */
        #empty;

        /** @type {Array<Object>} */
        #files = [];

        #frame = null;

        /**
         * @param {HTMLElement} root The `.eim-files` container.
         */
        constructor(root) {
            this.#root  = root;
            this.#list  = root.querySelector('.eim-files-list');
            this.#empty = root.querySelector('.eim-files-empty');

            if (!this.#list) return;

            window.eimFilePickers = window.eimFilePickers || {};
            if (root.id) window.eimFilePickers[root.id] = this;

            let initial = [];
            try { initial = JSON.parse(root.dataset.files || '[]'); } catch { initial = []; }
            this.setFiles(initial);

            const add = root.querySelector('.eim-files-add');
            if (add) {
                if (window.wp?.media) {
                    add.addEventListener('click', () => this.#openMediaFrame());
                } else {
                    add.disabled = true;
                }
            }

            this.#list.addEventListener('click', (e) => {
                const button = e.target.closest('button[data-index]');
                if (!button) return;
                e.preventDefault();
                const index = Number(button.dataset.index);
                if (button.classList.contains('eim-file-remove')) {
                    this.#removeAt(index);
                } else if (button.dataset.move) {
                    this.#moveBy(index, Number(button.dataset.move));
                }
            });
        }

        /**
         * Replaces the field's files.
         *
         * @param {Array<Object>} files
         */
        setFiles(files) {
            this.#files = [];
            for (const file of Array.isArray(files) ? files : []) {
                this.#add(file);
            }
            this.#render();
        }

        /** Removes every file from the field. */
        clear() {
            this.setFiles([]);
        }

        #add(file) {
            const id = Number(file?.id || 0);
            if (id <= 0 || this.#files.some((f) => Number(f.id) === id)) return;
            this.#files.push({ ...file, id });
        }

        #removeAt(index) {
            if (index < 0 || index >= this.#files.length) return;
            this.#files.splice(index, 1);
            this.#render();
        }

        #moveBy(index, delta) {
            const target = index + delta;
            if (index < 0 || target < 0 || target >= this.#files.length) return;
            const [file] = this.#files.splice(index, 1);
            this.#files.splice(target, 0, file);
            this.#render();
        }

        #openMediaFrame() {
            if (!this.#frame) {
                this.#frame = window.wp.media({
                    title: 'Attach Files',
                    button: { text: 'Attach Selected Files' },
                    multiple: true,
                });
                this.#frame.on('open', () => {
                    this.#frame.state().get('selection').reset();
                });
                this.#frame.on('select', () => {
                    const selection = this.#frame.state().get('selection');
                    selection.each((model) => this.#add(FilePicker.fromMedia(model.toJSON())));
                    this.#render();
                });
            }
            this.#frame.open();
        }

        /**
         * Converts a wp.media attachment JSON object to a file object.
         *
         * @param {Object} a
         * @returns {Object}
         */
        static fromMedia(a) {
            const isImage = a.type === 'image';
            return {
                id:        a.id || 0,
                title:     a.title || a.filename || 'File',
                filename:  a.filename || a.title || 'File',
                url:       a.url || '',
                mime:      a.mime || '',
                kind:      isImage ? 'image' : (a.mime === 'application/pdf' ? 'pdf' : 'file'),
                thumb_url: isImage ? (a.sizes?.thumbnail?.url || a.sizes?.medium?.url || a.url || '') : '',
                size:      a.filesizeHumanReadable || '',
            };
        }

        #render() {
            this.#list.replaceChildren();

            this.#files.forEach((file, index) => {
                const li = document.createElement('li');
                li.className = 'eim-file';

                const hidden = document.createElement('input');
                hidden.type  = 'hidden';
                hidden.name  = 'attachment_ids[]';
                hidden.value = String(file.id);

                const preview = document.createElement('span');
                preview.className = 'eim-file-preview';
                if (file.kind === 'image' && file.thumb_url) {
                    const img = document.createElement('img');
                    img.src = file.thumb_url;
                    img.alt = '';
                    img.loading = 'lazy';
                    preview.appendChild(img);
                } else {
                    const icon = document.createElement('span');
                    icon.className = 'dashicons ' + (file.kind === 'pdf' ? 'dashicons-pdf' : 'dashicons-media-default');
                    icon.setAttribute('aria-hidden', 'true');
                    preview.appendChild(icon);
                }

                const info = document.createElement('span');
                info.className = 'eim-file-info';
                const link = document.createElement('a');
                link.href = file.url || '#';
                link.target = '_blank';
                link.rel = 'noopener';
                link.textContent = file.filename || file.title || 'File';
                info.appendChild(link);
                const metaParts = [];
                if (file.title && file.title !== file.filename) metaParts.push(file.title);
                if (file.size) metaParts.push(file.size);
                if (metaParts.length) {
                    const meta = document.createElement('span');
                    meta.className = 'eim-file-meta';
                    meta.textContent = metaParts.join(' · ');
                    info.appendChild(meta);
                }

                const actions = document.createElement('span');
                actions.className = 'eim-file-actions';
                if (this.#files.length > 1) {
                    actions.append(
                        FilePicker.#button('↑', 'eim-file-move', `Move ${file.filename || 'file'} up`, index, index === 0, '-1'),
                        FilePicker.#button('↓', 'eim-file-move', `Move ${file.filename || 'file'} down`, index, index === this.#files.length - 1, '1'),
                    );
                }
                actions.appendChild(FilePicker.#button('Remove', 'eim-file-remove', `Remove ${file.filename || 'file'}`, index, false));

                li.append(hidden, preview, info, actions);
                this.#list.appendChild(li);
            });

            const hasFiles = this.#files.length > 0;
            this.#list.hidden = !hasFiles;
            if (this.#empty) this.#empty.hidden = hasFiles;
        }

        static #button(text, className, label, index, disabled, move = '') {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'button-link ' + className;
            btn.textContent = text;
            btn.disabled = disabled;
            btn.dataset.index = String(index);
            if (move) btn.dataset.move = move;
            btn.setAttribute('aria-label', label);
            return btn;
        }
    }

    document.addEventListener('DOMContentLoaded', () => {
        for (const el of document.querySelectorAll('.eim-files')) {
            new FilePicker(el);
        }
    });
})();
