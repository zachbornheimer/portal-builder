<script>
import Field from "./Field.svelte";

const FOLDER_OPEN_PREFIX = "https://drive.google.com/drive/folders/";

/**
 * @typedef {Object} Props
 * @property {string} kicker
 * @property {string} id Folder input id.
 * @property {string} label Folder input label.
 * @property {string} value Folder input value.
 * @property {string} folderId Parsed Drive id, linked when there is no problem.
 * @property {string} problem Why the folder cannot be used, or "".
 * @property {(e: Event) => void} oninput
 * @property {import('svelte').Snippet} [children] Fields above the folder input.
 */

/** @type {Props} */
let { kicker, id, label, value, folderId, problem, oninput, children } =
  $props();
</script>

<div class="dg-dest-card cardish">
  <p class="dg-dest-card-kicker">{kicker}</p>
  {@render children?.()}
  <Field
    {id}
    {label}
    placeholder="Paste a Drive folder URL or id"
    {value}
    {oninput}
  />
  {#if problem}
    <p class="dg-dest-status" role="status">{problem}</p>
  {:else}
    <p class="dg-dest-status dg-dest-status--set">
      <a
        href={`${FOLDER_OPEN_PREFIX}${folderId}`}
        target="_blank"
        rel="noopener"
      >Open folder</a>
    </p>
  {/if}
</div>
