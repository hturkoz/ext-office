/**
 * This file is part of the Hanefi Turkoz - ext-office - EspoCRM extension.
 *
 * Hanefi Turkoz - hanefi.turkoz@gmail.com
 * Copyright (C) 2026 - * Hanefi Turkoz
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 *
 * The interactive user interfaces in modified source and object code versions
 * of this program must display Appropriate Legal Notices, as required under
 * Section 5 of the GNU Affero General Public License version 3.
 */

const ITEM_NAME = 'printToWord';
const AFTER_ITEM_NAME = 'printPdf';
const ICON_CLASS = 'far fa-file-word';

/**
 * Adds a "Print to Word" item to every detail view dropdown,
 * right after "Print to PDF", only when a Template exists for the entity type.
 */
export default class OfficeHandler {

    /**
     * @param {module:views/record/detail} view
     */
    constructor(view) {
        /** @private */
        this.view = view;
    }

    process() {
        const view = this.view;

        if (!this.isApplicable()) {
            return;
        }

        this.addItem();

        view.listenToOnce(view, 'after:render', () => this.fixItem());
    }

    /**
     * @private
     * @return {boolean}
     */
    isApplicable() {
        const view = this.view;
        const entityType = view.entityType;

        if (!entityType || entityType === 'Template') {
            return false;
        }

        if (!view.getAcl().checkScope('Template', 'read')) {
            return false;
        }

        const list = view.getHelper().getAppParam('templateEntityTypeList');

        return Array.isArray(list) && list.includes(entityType);
    }

    /** @private */
    addItem() {
        const view = this.view;

        const item = {
            name: ITEM_NAME,
            text: view.translate('Print to Word', 'labels', 'Global'),
            iconClass: ICON_CLASS,
            onClick: () => this.selectTemplate(),
        };

        const index = view.dropdownItemList.findIndex(it => it.name === AFTER_ITEM_NAME);

        if (index >= 0) {
            // Right after "Print to PDF".
            view.dropdownItemList.splice(index + 1, 0, item);

            return;
        }

        view.addDropdownItem(item);
    }

    /**
     * Fallbacks, if the position or the icon was not applied by the core.
     *
     * @private
     */
    fixItem() {
        const $el = this.view.$el;

        const $link = $el.find(`[data-action="${ITEM_NAME}"]`).first();

        if (!$link.length) {
            return;
        }

        const $item = $link.closest('li');
        const $pdfItem = $el.find(`[data-action="${AFTER_ITEM_NAME}"]`).first().closest('li');

        if ($pdfItem.length && !$item.prev().is($pdfItem)) {
            $item.insertAfter($pdfItem);
        }

        if (!$link.find('[class*="fa-"]').length) {
            $link.prepend($('<span>').addClass(ICON_CLASS)).prepend(' ');
        }
    }

    /** @private */
    selectTemplate() {
        const view = this.view;

        view.createView('pdfTemplate', 'views/modals/select-template', {
            entityType: view.model.entityType,
        }, modalView => {
            modalView.render();

            view.listenToOnce(modalView, 'select', model => {
                modalView.close();

                this.print(model.id);
            });
        });
    }

    /**
     * @private
     * @param {string} templateId
     */
    async print(templateId) {
        const view = this.view;

        Espo.Ui.notify(view.translate('pleaseWait', 'messages'));

        try {
            const response = await Espo.Ajax.postRequest('Office/print', {
                entityType: view.model.entityType,
                id: view.model.id,
                templateId: templateId,
                format: 'Word',
            });

            this.download(response);
        } finally {
            Espo.Ui.notify(false);
        }
    }

    /**
     * @private
     * @param {{filename: string, mimeType: string, contents: string}} response
     */
    download(response) {
        const bytes = Uint8Array.from(atob(response.contents), c => c.charCodeAt(0));
        const blob = new Blob([bytes], {type: response.mimeType});
        const url = URL.createObjectURL(blob);

        const link = document.createElement('a');

        link.href = url;
        link.download = response.filename;
        link.click();

        setTimeout(() => URL.revokeObjectURL(url), 1000);
    }
}
