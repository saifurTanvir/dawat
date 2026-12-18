// F210 (owner, 18 Dec): each meal has its own header colour — lunch warm, dinner dusk —
// so a meal's header reads as a header (customer and cook apps alike).
const TONES = {
    breakfast: { head: 'bg-leaf-soft text-leaf-deep', border: 'border-leaf-soft' },
    lunch: { head: 'bg-turmeric-soft text-ink', border: 'border-turmeric-soft' },
    snack: { head: 'bg-leaf-soft text-leaf-deep', border: 'border-leaf-soft' },
    dinner: { head: 'bg-[#e3e7f7] text-[#24306b]', border: 'border-[#e3e7f7]' },
};

export const mealTone = (slot) => TONES[slot] ?? TONES.lunch;
