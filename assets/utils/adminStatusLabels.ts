// Libellés français des statuts bruts affichés dans l'admin (admin en français
// uniquement, d'où les chaînes en dur). Un statut inconnu s'affiche tel quel.

const QUOTE: Record<string, string> = {
  pending: 'À examiner',
  accepted: 'Accepté — attente signature',
  signed: 'Signé — attente paiement',
  deposit_paid: 'Acompte payé',
  active: 'Actif',
  declined: 'Refusé',
  cancelled: 'Annulé',
};

const HEALTH: Record<string, string> = {
  ok: 'En ligne',
  unreachable: 'Injoignable',
  unauthorized: 'Token rejeté',
  forbidden: 'Scope manquant',
  opt_in_off: 'Opt-in désactivé',
  http_error: 'Erreur HTTP',
  invalid_body: 'Réponse invalide',
};

// Statuts d'abonnement Stripe (Subscription.status).
const SUBSCRIPTION: Record<string, string> = {
  active: 'Actif',
  trialing: "En période d'essai",
  past_due: 'Paiement en retard',
  unpaid: 'Impayé',
  canceled: 'Résilié',
  incomplete: 'Incomplet',
  incomplete_expired: 'Expiré (incomplet)',
  paused: 'En pause',
};

export function quoteStatusLabel(status: string): string {
  return QUOTE[status] ?? status;
}

export function healthStatusLabel(status: string | null): string {
  if (status === null) return 'Jamais vérifié';
  return HEALTH[status] ?? status;
}

export function subscriptionStatusLabel(status: string): string {
  return SUBSCRIPTION[status] ?? status;
}
