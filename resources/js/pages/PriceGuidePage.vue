<template>
    <!-- F145: which meal might sell for how much, and what the cook would get. The team keeps the list. -->
    <section class="pt-4" aria-labelledby="price-guide-title">
        <RouterLink :to="{ name: 'cook' }" class="text-sm text-leaf">← আমার রান্নাঘর</RouterLink>
        <h1 id="price-guide-title" class="mt-2 font-serif text-2xl font-bold">কোন খাবারের সম্ভাব্য দাম কত রাখবেন</h1>
        <p class="mt-1 text-sm text-muted">প্লেটপ্রতি দাম। এটা শুধু ধারণা দেওয়ার জন্য, দাম আপনি নিজেই ঠিক করবেন।</p>

        <PriceGuideList />
    </section>
</template>

<script setup>
import PriceGuideList from '@/components/PriceGuideList.vue';
</script>
