// This file is part of Moodle - https://moodle.org/

/**
 * Keep the global model catalogue aligned with its provider connection.
 *
 * @module     block_aiassistant/default_model_selector
 * @copyright  2026 StudioLXD
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Initialise the connection-aware model control.
 *
 * @param {Object} config Element identifiers, setting name, and model catalogues.
 */
export const init = (config) => {
    const connection = document.getElementById(config.connectionId);
    const source = document.getElementById(`${config.settingId}_source`);
    const catalogue = document.getElementById(`${config.settingId}_catalogue`);
    const manual = document.getElementById(`${config.settingId}_manual`);
    const catalogueContainer = document.getElementById(`${config.settingId}_catalogue_container`);
    const manualContainer = document.getElementById(`${config.settingId}_manual_container`);
    if (!connection || !source || !catalogue || !manual || !catalogueContainer || !manualContainer) {
        return;
    }

    const catalogueOption = source.querySelector('option[value="catalogue"]');
    const syncMode = () => {
        const useCatalogue = source.value === 'catalogue' && catalogue.options.length > 0;
        catalogueContainer.hidden = !useCatalogue;
        catalogue.disabled = !useCatalogue;
        catalogue.name = useCatalogue ? config.settingName : '';
        manualContainer.hidden = useCatalogue;
        manual.disabled = useCatalogue;
        manual.name = useCatalogue ? '' : config.settingName;
    };

    const syncConnection = () => {
        const previous = catalogue.value;
        const models = config.catalogues[String(connection.value)] || {};
        catalogue.replaceChildren();
        Object.entries(models).forEach(([value, label]) => {
            catalogue.add(new Option(label, value, false, value === previous));
        });
        const hasModels = catalogue.options.length > 0;
        catalogueOption.disabled = !hasModels;
        if (!hasModels || (source.value === 'manual' && manual.value !== '')) {
            source.value = 'manual';
        } else {
            source.value = 'catalogue';
        }
        syncMode();
    };

    connection.addEventListener('change', syncConnection);
    source.addEventListener('change', syncMode);
    syncMode();
};
