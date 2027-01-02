<script>
import { Label, RadioGroup } from "bits-ui";

/**
 * @typedef {{ id: string, value: string, label: string }} RadioOption
 * @typedef {Object} Props
 * @property {string} id Base id; the group label is `${id}-label`.
 * @property {string} label
 * @property {string} value
 * @property {RadioOption[]} options
 * @property {(value: string) => void} onValueChange
 */

/** @type {Props} */
let { id, label, value, options, onValueChange } = $props();
</script>

<p class="dg-field-label" id={`${id}-label`}>{label}</p>
<RadioGroup.Root
  {value}
  aria-labelledby={`${id}-label`}
  onValueChange={(next) => {
    if (next) onValueChange(next);
  }}
>
  {#each options as option (option.value)}
    <div class="dg-check-row">
      <RadioGroup.Item id={option.id} value={option.value} class="dg-radio" />
      <Label.Root for={option.id}>{option.label}</Label.Root>
    </div>
  {/each}
</RadioGroup.Root>
