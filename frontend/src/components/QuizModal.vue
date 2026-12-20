<script setup>
import { ref, computed, onMounted, onUnmounted } from 'vue';
import { api } from '../api.js';
import { store, t, refreshQuizSession, refreshProfile, addToast, formatApiError } from '../store.js';

const emit = defineEmits(['close']);

const loading = ref(false);
const selectedIdx = ref(null);
const lastFeedback = ref(null);
const pendingSession = ref(null);

const session = computed(() => store.quizSession);
const question = computed(() => {
  if (lastFeedback.value) return lastFeedback.value.question;
  return session.value?.currentQuestion || null;
});

async function pickOption(idx) {
  if (lastFeedback.value || !question.value || loading.value) return;
  selectedIdx.value = idx;
  loading.value = true;
  const activeQ = question.value;

  try {
    const res = await api.submitQuizAnswer({
      question_id: activeQ.id,
      selected_index: idx,
    });
    lastFeedback.value = {
      question: activeQ,
      is_correct: res.is_correct,
      correct_index: res.correct_index,
      reward: res.reward,
      explanation_ru: res.explanation_ru,
      explanation_en: res.explanation_en,
    };
    pendingSession.value = res.session;
    store.profile.balance = res.balance;
    await refreshProfile();
  } catch (err) {
    addToast(formatApiError(err.message));
  } finally {
    loading.value = false;
  }
}

function commitPendingSession() {
  if (pendingSession.value) {
    store.quizSession = pendingSession.value;
    pendingSession.value = null;
  }
}

function closeModal() {
  commitPendingSession();
  emit('close');
}

function handleEsc(e) {
  if (e.key === 'Escape') closeModal();
}

onMounted(() => {
  document.addEventListener('keydown', handleEsc);
});

onUnmounted(() => {
  document.removeEventListener('keydown', handleEsc);
  commitPendingSession();
});

async function advanceStep() {
  if (pendingSession.value) {
    commitPendingSession();
  } else {
    await refreshQuizSession();
  }
  lastFeedback.value = null;
  selectedIdx.value = null;
}

function stepClass(stepIdx) {
  const answers = (pendingSession.value || session.value)?.answers || [];
  const ans = answers[stepIdx];
  if (ans) return ans.is_correct ? 'ok' : 'bad';
  if (stepIdx === answers.length) return 'current';
  return '';
}
</script>

<template>
  <div class="modal-backdrop" @click.self="closeModal">
    <div class="modal-panel" role="dialog" aria-modal="true">
      <div class="section-head" style="margin-bottom: 12px;">
        <div>
          <div class="quiz-kicker">{{ t('quizDailyTag') }}</div>
          <h3 class="section-title" style="margin-top: 2px;">
            {{
              question
                ? t('quizStepLabel', { step: question.step, total: session?.totalQuestions || 9 })
                : t('quizSummaryTitle')
            }}
          </h3>
        </div>
        <button class="btn btn-sm" type="button" @click="closeModal">{{ t('quizClose') }}</button>
      </div>

      <!-- 9-step progress bar -->
      <div class="quiz-progress-bar">
        <div
          v-for="i in (session?.totalQuestions || 9)"
          :key="i"
          class="quiz-step-seg"
          :class="stepClass(i - 1)"
        ></div>
      </div>

      <!-- Completed summary -->
      <div v-if="!question && session?.completed" class="quiz-summary">
        <div class="balance-hero" style="margin: 8px 0;">
          +{{ session.totalReward }} <span style="color: var(--accent);">CR</span>
        </div>
        <p class="section-sub" style="margin-bottom: 16px;">
          {{ t('quizSummaryScore', { correct: session.correctCount, total: session.totalQuestions }) }}
        </p>
        <button type="button" class="btn btn-primary" @click="closeModal">
          {{ t('quizClose') }}
        </button>
      </div>

      <!-- Active question -->
      <template v-else-if="question">
        <div style="display: flex; align-items: center; justify-content: space-between; margin: 12px 0 10px; font-size: 12.5px; color: var(--ink-muted);">
          <span class="mono">{{ t('quizYear') }} {{ question.year }}</span>
          <span class="mono" style="color: var(--accent); font-weight: 600;">+{{ question.reward }} CR</span>
        </div>

        <p style="font-size: 16px; font-weight: 600; margin: 0 0 14px; line-height: 1.4;">
          {{ store.profile.lang === 'en' ? question.question_en : question.question_ru }}
        </p>

        <div style="display: flex; flex-direction: column; gap: 8px;">
          <button
            v-for="(opt, idx) in (store.profile.lang === 'en' ? question.options_en : question.options_ru)"
            :key="idx"
            type="button"
            class="quiz-option"
            :class="{
              correct: lastFeedback && idx === lastFeedback.correct_index,
              wrong: lastFeedback && idx === selectedIdx && !lastFeedback.is_correct,
            }"
            :disabled="Boolean(lastFeedback) || loading"
            @click="pickOption(idx)"
          >
            <span class="mono" style="color: var(--ink-muted); width: 20px;">{{ String.fromCharCode(65 + idx) }}.</span>
            <span>{{ opt }}</span>
          </button>
        </div>

        <div
          v-if="lastFeedback"
          style="margin-top: 16px; padding: 14px; border-radius: var(--radius-md); background: var(--bg-surface-2); border: 1px solid var(--border-subtle);"
        >
          <div style="font-weight: 700; margin-bottom: 6px;" :style="{ color: lastFeedback.is_correct ? 'var(--status-green)' : 'var(--status-red)' }">
            {{ lastFeedback.is_correct ? `${t('quizCorrect')} · +${lastFeedback.reward} CR` : t('quizWrong') }}
          </div>
          <p style="margin: 0 0 12px; font-size: 13.5px; color: var(--ink-secondary); max-width: 65ch;">
            {{ store.profile.lang === 'en' ? lastFeedback.explanation_en : lastFeedback.explanation_ru }}
          </p>
          <div style="display: flex; justify-content: flex-end;">
            <button type="button" class="btn btn-primary btn-sm" @click="advanceStep">
              {{ pendingSession?.completed ? t('quizFinishBtn') : t('quizNextBtn') }}
            </button>
          </div>
        </div>
      </template>
    </div>
  </div>
</template>
