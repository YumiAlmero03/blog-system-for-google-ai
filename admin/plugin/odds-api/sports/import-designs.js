const form = document.getElementById('import-design-form');

if (form) {
  const fileInput = document.getElementById('import-layout-file');
  const sourceSelect = document.getElementById('import-source-index');
  const status = document.getElementById('import-layout-status');

  fileInput.addEventListener('change', async () => {
    sourceSelect.replaceChildren();
    sourceSelect.disabled = true;
    const placeholder = document.createElement('option');
    placeholder.value = '';
    placeholder.textContent = 'Choose a saved layout';
    placeholder.disabled = true;
    placeholder.selected = true;
    sourceSelect.append(placeholder);

    const file = fileInput.files?.[0];
    if (!file) {
      status.textContent = 'Upload a saved JSON file to choose a design.';
      return;
    }
    if (file.size > 5 * 1024 * 1024) {
      status.textContent = 'Layout file must be 5 MB or smaller.';
      return;
    }

    try {
      const data = JSON.parse(await file.text());
      if (data?.format !== 'sports-layouts' || data?.version !== 1 || !Array.isArray(data.layouts) || data.layouts.length < 1 || data.layouts.length > 1000) {
        throw new Error('Choose a version 1 sports-layouts export containing 1-1000 layouts.');
      }

      for (const [index, layout] of data.layouts.entries()) {
        const option = document.createElement('option');
        option.value = String(index);
        const title = typeof layout?.title === 'string' && layout.title ? layout.title : `Layout ${index + 1}`;
        const sport = typeof layout?.sport === 'string' ? layout.sport : 'unknown sport';
        const markets = typeof layout?.markets === 'string' ? layout.markets : 'h2h';
        option.textContent = `${title} - ${sport} (${markets})`;
        sourceSelect.append(option);
      }
      sourceSelect.disabled = false;
      status.textContent = `${data.layouts.length} saved layout(s) found. Select one and choose its destination category/type.`;
    } catch (error) {
      status.textContent = error instanceof Error ? error.message : 'The selected file is not valid sports-layout JSON.';
    }
  });
}
