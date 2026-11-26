// @php-wasm/node selects a major.minor series, not an exact patch release.
// Verify the binary after loading so an older cached build cannot pass as 8.5.13.
export async function loadCheckedPHPRuntime({ PHP, loadNodeRuntime, requested = process.env.PHP_VERSION || '8.5.13' }) {
  if (!/^\d+\.\d+(?:\.\d+)?$/.test(requested)) {
    throw new Error(`Invalid PHP_VERSION: ${requested}`);
  }
  const series = requested.split('.').slice(0, 2).join('.');
  const php = new PHP(await loadNodeRuntime(series, { emscriptenOptions: { processId: 1 } }));
  try {
    const result = await php.run({ code: '<?php echo PHP_VERSION;' });
    const actual = result.text.trim();
    const matches = requested.split('.').length === 3
      ? actual === requested
      : actual.startsWith(series + '.');
    const patch = Number(actual.split('.')[2]);
    const minimumPatch = { '8.3': 37, '8.5': 13 }[series] || 0;
    if (result.exitCode || !matches || !Number.isInteger(patch) || patch < minimumPatch) {
      throw new Error(`Requested PHP ${requested} (minimum patch for this series: ${minimumPatch}), but the installed WASM provides ${actual || 'no version'}. Update the @php-wasm packages or use native PHP/Docker.`);
    }
    return php;
  } catch (error) {
    php.exit();
    throw error;
  }
}
