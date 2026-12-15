import IncomeExpenseManager from '../components/IncomeExpenseManager';
import { expenseApi } from '../api/incomeExpenseApi';

export default function ExpensePage() {
  return <IncomeExpenseManager kind="expense" api={expenseApi} title="Expense" />;
}
